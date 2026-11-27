<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use RefreshDatabase;

    public function test_root_redirects_to_dashboard(): void
    {
        $this->signIn();

        $this->get('/')->assertRedirect('/dashboard');
    }

    public function test_dashboard_renders(): void
    {
        $this->signIn();

        $this->get('/dashboard')
            ->assertStatus(200)
            ->assertSee('Dashboard');
    }
}
