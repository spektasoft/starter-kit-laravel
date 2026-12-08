<?php

namespace Tests\Support;

use Tests\TestCase;

abstract class FilamentResourceTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['admin-panel.restrict_access' => false]);
    }
}
