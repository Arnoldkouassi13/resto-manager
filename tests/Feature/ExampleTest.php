<?php

declare(strict_types=1);

namespace Tests\Feature;

use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    public function test_root_shows_the_public_landing_page_to_guests(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Public/Welcome')
                ->where('trialUrl', route('trial.index'))
                ->where('loginUrl', route('login')));
    }
}
