<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\SchemaState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class LozinkaTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        SchemaState::flushMemo();
        parent::tearDown();
    }

    private function korisnik(string $lozinka): User
    {
        return User::forceCreate(['name' => 'Проба', 'email' => 'proba@example.test', 'password' => $lozinka, 'is_super' => true, 'is_active' => true]);
    }

    public function test_privremena_bara_nova_i_koga_bazata_ceka_migracija(): void
    {
        $u = $this->korisnik('kratka123');
        $u->createToken('PC');
        // Токму така е при првата најава на серверот: кодот е нов, базата уште не.
        DB::table('migrations')->where('migration', SchemaState::head())->delete();
        SchemaState::flushMemo();

        $this->post('/login', ['email' => $u->email, 'password' => 'kratka123'])->assertRedirect('/lozinka')->assertCookieMissing(auth()->guard('web')->getRecallerName());
        $this->get('/')->assertRedirect('/lozinka');
        $this->post('/projekt/migriraj')->assertRedirect('/lozinka');
        $this->get('/lozinka')->assertOk()->assertSee('привремена лозинка')->assertDontSee('Сегашна лозинка');

        $this->post('/lozinka', ['password' => 'kratka123', 'password_confirmation' => 'kratka123'])->assertSessionHasErrors('password');
        $this->post('/lozinka', ['password' => 'nova-lozinka-1', 'password_confirmation' => 'nova-lozinka-2'])->assertSessionHasErrors('password');
        $this->get('/')->assertRedirect('/lozinka');

        $this->post('/lozinka', ['password' => 'nova-lozinka-1', 'password_confirmation' => 'nova-lozinka-1'])->assertRedirect('/');
        $this->get('/')->assertOk()->assertSee('Мигрирај');
        $u->refresh();
        $this->assertTrue(Hash::check('nova-lozinka-1', $u->password));
        $this->assertSame(0, $u->tokens()->count());
    }

    public function test_programata_ne_dava_token_so_privremena(): void
    {
        $u = $this->korisnik('kratka123');
        $this->postJson('/api/v1/login', ['email' => $u->email, 'password' => 'kratka123', 'device_name' => 'PC'])
            ->assertForbidden()->assertJsonPath('error', 'password_change_required');
        $this->assertSame(0, $u->tokens()->count());
        // Погрешна лозинка не открива дека сметката чека промена.
        $this->postJson('/api/v1/login', ['email' => $u->email, 'password' => 'druga', 'device_name' => 'PC'])->assertUnauthorized();
    }

    public function test_promena_po_zelba_ja_bara_segashnata(): void
    {
        $u = $this->korisnik('dolga-lozinka-1');
        $this->get('/lozinka')->assertRedirect('/login');
        $this->post('/login', ['email' => $u->email, 'password' => 'dolga-lozinka-1'])->assertRedirect('/lozinka'); // таму беше тргнат
        $this->get('/lozinka')->assertOk()->assertSee('Сегашна лозинка');
        $nova = ['password' => 'nova-lozinka-1', 'password_confirmation' => 'nova-lozinka-1'];
        $this->post('/lozinka', $nova)->assertSessionHasErrors('current');
        $this->post('/lozinka', $nova + ['current' => 'pogresna-lozinka'])->assertSessionHasErrors('current');
        $this->post('/lozinka', $nova + ['current' => 'dolga-lozinka-1'])->assertRedirect('/');
        $this->assertTrue(Hash::check('nova-lozinka-1', $u->refresh()->password));
    }
}
