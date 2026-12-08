<?php

namespace App\Http\Controllers\Api\V1;

use App\Concerns\AuthorizesRequestsWithTokens;
use App\Data\UserData;
use App\Http\Controllers\Controller;
use App\Models\Export;
use App\Models\Import;
use App\Models\Media;
use App\Models\Page;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Support\AccountInput;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\AbstractPaginator;
use Illuminate\Support\Enumerable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Laravel\Fortify\Fortify;

class UserController extends Controller
{
    use AuthorizesRequestsWithTokens;

    private const SORT_COLUMNS = ['id', 'name', 'email', 'email_verified_at', 'created_at', 'updated_at'];

    private const PERMISSION_RESOURCES = [
        'export' => Export::class,
        'import' => Import::class,
        'media' => Media::class,
        'page' => Page::class,
        'permission' => Permission::class,
        'role' => Role::class,
        'user' => User::class,
    ];

    /**
     * @return AbstractPaginator<int, UserData>|Enumerable<int, UserData>
     */
    public function index()
    {
        $this->authorizeTokenAndPolicy('read', 'viewAny', User::class);

        // New format: sort=column:direction (e.g. "id:asc", "name:desc").
        // Legacy format: tableSortColumn + tableSortDirection are still supported.
        // The new `sort` parameter takes precedence when present.
        $validated = Validator::make(request()->all(), ['sort' => ['nullable', 'string', 'max:255']])->validate();
        /** @var string|null */
        $sort = $validated['sort'] ?? null;
        $columnField = $sort === null ? 'tableSortColumn' : 'sort';
        $directionField = 'tableSortDirection';

        if ($sort !== null && str_contains($sort, ':')) {
            [$sortColumn, $sortDirection] = explode(':', $sort, 2);
            $directionField = 'sort';
        } else {
            $sortColumn = $sort ?? request()->input('tableSortColumn') ?? 'id';
            $sortDirection = request()->input('tableSortDirection') ?? 'asc';
        }

        Validator::make([$columnField => $sortColumn], [
            $columnField => ['bail', 'required', 'string', Rule::in(self::SORT_COLUMNS)],
        ])->validate();
        $sortDirection = is_string($sortDirection) ? strtolower($sortDirection) : $sortDirection;
        Validator::make([$directionField => $sortDirection], [
            $directionField => ['bail', 'required', 'string', Rule::in(['asc', 'desc'])],
        ])->validate();

        /** @var string $sortColumn */
        /** @var 'asc'|'desc' $sortDirection */
        $users = User::orderBy($sortColumn, $sortDirection)
            ->paginate();

        return UserData::collect($users);
    }

    public function me(): UserData
    {
        return UserData::from(User::auth());
    }

    public function show(User $user): UserData
    {
        $this->authorizeTokenAndPolicy('read', 'view', $user);

        return UserData::from($user);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeTokenAndPolicy('create', 'create', User::class);

        $this->normalizeUsername($request);
        $input = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'email' => ['required', ...AccountInput::EMAIL_RULES, 'unique:users'],
            'password' => ['required', ...AccountInput::passwordRules()],
        ])->validate();

        /** @var string */
        $password = $input['password'];

        User::create([
            'name' => $input['name'],
            'email' => $input['email'],
            'password' => Hash::make($password),
        ]);

        return response()->json(
            ['message' => 'User created successfully!'],
            JsonResponse::HTTP_CREATED
        );
    }

    public function update(User $user, Request $request): JsonResponse
    {
        $this->authorizeTokenAndPolicy('update', 'update', $user);

        $this->normalizeUsername($request);
        /** @var array{name?: string, email?: string, password?: string|null} $input */
        $input = Validator::make($request->all(), [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'email' => ['sometimes', 'required', ...AccountInput::EMAIL_RULES, Rule::unique('users')->ignore($user)],
            'password' => ['nullable', ...AccountInput::passwordRules()],
        ])->validate();

        /** @var string|null $password */
        $password = $input['password'] ?? null;
        unset($input['password']);

        try {
            if ($password !== null) {
                $input['password'] = Hash::make($password);
            }

            $user->fill($input)->saveWithPasswordRevocation();
        } catch (Exception $e) {
            report($e);

            return response()->json(['message' => 'Failed to update user.'], JsonResponse::HTTP_INTERNAL_SERVER_ERROR);
        }

        return response()->json(['message' => 'User updated successfully!'], JsonResponse::HTTP_ACCEPTED);
    }

    public function destroy(User $user): JsonResponse
    {
        $this->authorizeTokenAndPolicy('delete', 'delete', $user);

        try {
            $user->deleteOrFail();
        } catch (Exception $e) {
            report($e);

            return response()->json(['message' => 'Failed to delete user.'], JsonResponse::HTTP_INTERNAL_SERVER_ERROR);
        }

        return response()->json(
            ['message' => 'User deleted successfully!'],
            JsonResponse::HTTP_OK
        );
    }

    public function can(Request $request): JsonResponse
    {
        $input = Validator::make($request->all(), [
            'action' => ['required', 'string', 'max:255'],
            'resource' => ['required', 'string', 'max:255'],
            'id' => ['nullable', 'ulid'],
        ])->validate();

        /** @var string $resource */
        $resource = $input['resource'];
        $resource = Str::lower($resource);
        if (! isset(self::PERMISSION_RESOURCES[$resource])) {
            $resource = Str::singular($resource);
        }
        Validator::make(['resource' => $resource], [
            'resource' => ['required', Rule::in(array_keys(self::PERMISSION_RESOURCES))],
        ])->validate();

        $modelClass = self::PERMISSION_RESOURCES[$resource];
        /** @var string|null $id */
        $id = $input['id'] ?? null;

        $model = $modelClass;
        if ($id !== null) {
            $model = $modelClass::find($id);
            abort_if($model === null, 404);
        }

        /** @var string $action */
        $action = $input['action'];
        if (! $request->user()?->can($action, $model)) {
            return response()->json(
                ['message' => 'Permission denied!'],
                JsonResponse::HTTP_FORBIDDEN
            );
        }

        return response()->json(
            ['message' => 'Permission granted!'],
            JsonResponse::HTTP_OK
        );
    }

    private function normalizeUsername(Request $request): void
    {
        $usernameKey = Fortify::username();
        $username = $request->input($usernameKey);
        if (config('fortify.lowercase_usernames') && is_string($username)) {
            $request->merge([$usernameKey => Str::lower($username)]);
        }
    }
}
