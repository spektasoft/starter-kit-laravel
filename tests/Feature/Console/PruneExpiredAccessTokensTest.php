<?php

namespace Tests\Feature\Console;

use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class PruneExpiredAccessTokensTest extends TestCase
{
    use RefreshDatabase;

    public function test_daily_pruning_respects_the_expiry_retention_window(): void
    {
        Artisan::call('schedule:list');
        $schedule = app(Schedule::class);
        $pruningEvents = array_values(array_filter(
            $schedule->events(),
            fn ($event): bool => str_contains($event->command ?? '', 'sanctum:prune-expired --hours=24'),
        ));

        $this->assertCount(1, $pruningEvents);
        $this->assertSame('0 0 * * *', $pruningEvents[0]->expression);

        $user = User::factory()->create();
        $expired = $user->createToken('expired', ['read'], now()->subHours(25));
        $recentlyExpired = $user->createToken('recently-expired', ['read'], now()->subHour());
        $valid = $user->createToken('valid', ['read'], now()->addHour());

        $this->assertSame(0, Artisan::call('sanctum:prune-expired', ['--hours' => 24]));

        $this->assertModelMissing($expired->accessToken);
        $this->assertModelExists($recentlyExpired->accessToken);
        $this->assertModelExists($valid->accessToken);
    }
}
