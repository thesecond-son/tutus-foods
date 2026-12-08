<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NoPublicRegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_register_page_is_not_available(): void
    {
        $this->get('/register')->assertNotFound();
    }

    public function test_register_post_does_not_create_a_user(): void
    {
        $this->post('/register', [
            'name' => 'Test',
            'email' => 'bot@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $this->assertSame(0, User::count());
    }
}
