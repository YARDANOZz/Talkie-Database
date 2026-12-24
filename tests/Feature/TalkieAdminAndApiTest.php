<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TalkieAdminAndApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_api_health_returns_ok(): void
    {
        $response = $this->getJson('/api/health');

        $response->assertOk()
            ->assertJson([
                'status' => 'ok',
                'app' => 'Talkie Database API',
            ]);
    }

    public function test_api_can_sync_user_and_manage_menfess_and_chats(): void
    {
        $this->withFirebaseToken('firebase-budi-1', 'budi.250121099@unimal.ac.id');

        $this->postJson('/api/users/sync', [
            'email' => 'budi.250121099@unimal.ac.id',
            'campus_short_name' => 'Unimal',
            'campus_full_name' => 'Universitas Malikussaleh',
            'angkatan' => '25',
            'nim_masked' => '250121***',
            'role_label' => "Mahasiswa Unimal '25",
        ])->assertOk()->assertJsonPath('status', 'synced');

        $this->postJson('/api/menfess', [
            'id' => 'menfess_test_101',
            'user_email' => 'budi.250121099@unimal.ac.id',
            'author_name' => 'Dikirim secara Anonim',
            'author_handle' => 'Baru saja • [Base Talkie (-Ikie!)]',
            'content' => 'Halo dari test Flutter!',
            'tag' => '#Curhat',
            'category' => 'Curhat',
        ])->assertCreated();

        $this->getJson('/api/menfess')
            ->assertOk()
            ->assertJsonFragment(['id' => 'menfess_test_101']);

        $this->postJson('/api/menfess/menfess_test_101/comments', [
            'id' => 'c_test_101',
            'author_name' => 'mindcast (Kamu)',
            'text' => 'Komentar test',
        ])->assertCreated();

        $this->postJson('/api/chats', [
            'id' => 'chat_test_101',
            'name' => 'Anonim #999',
            'tag' => 'Curhat',
            'initial_message' => 'Halo anonim!',
            'initial_message_id' => 'msg_test_101',
        ])->assertCreated();

        $this->getJson('/api/chats')
            ->assertOk()
            ->assertJsonFragment(['id' => 'chat_test_101']);
    }

    public function test_admin_dashboard_routes_work_when_authenticated(): void
    {
        $admin = User::where('email', 'admin@talkie.ac.id')->firstOrFail();

        $this->get('/admin')->assertRedirect('/login');
        $this->get('/login')
            ->assertOk()
            ->assertDontSee('admin@talkie.ac.id');

        $this->actingAs($admin)
            ->get('/admin')
            ->assertOk()
            ->assertSee('Overview Database Talkie');

        $this->actingAs($admin)
            ->get('/admin/users')
            ->assertOk()
            ->assertSee('Manajemen Pengguna Kampus');

        $this->actingAs($admin)
            ->get('/admin/menfess')
            ->assertOk()
            ->assertSee('Manajemen & Moderasi Menfess');

        $this->actingAs($admin)
            ->get('/admin/chats')
            ->assertNotFound();
    }

    public function test_admin_login_succeeds_even_when_users_table_was_empty(): void
    {
        User::query()->delete();

        $response = $this->post('/login', [
            'email' => 'ADMIN@TALKIE.AC.ID ',
            'password' => 'password',
        ]);

        $response->assertRedirect(route('admin.dashboard'));
        $this->assertAuthenticated();
        $this->assertDatabaseHas('users', [
            'email' => 'admin@talkie.ac.id',
        ]);
    }
}
