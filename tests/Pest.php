<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    // A test that makes an unfaked HTTP request fails instead of reaching the network.
    ->beforeEach(fn () => Http::preventStrayRequests())
    ->in('Feature');
