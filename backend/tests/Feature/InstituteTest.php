<?php

namespace Tests\Feature;

use App\Mail\SubscriptionConfirmed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class InstituteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function signIn(string $username): void
    {
        $this->postJson('/api/login',['username'=>$username,'password'=>'ChefShop@2026'])->assertOk();
    }

    public function test_profile_full_lifecycle_and_login(): void
    {
        Mail::fake();
        $data = ['username'=>'mariam','name'=>'Mariam','email'=>'mariam@example.test','password'=>'ChefShop@2026',
            'card'=>['last4'=>'4242','expiry'=>'12/29','holder'=>'Mariam'],'preferences'=>['newsletter'=>true]];
        $this->postJson('/api/register',[...$data,'role'=>'admin'])->assertUnprocessable();
        Mail::assertNothingSent();
        $this->postJson('/api/register',$data)->assertCreated();
        Mail::assertSent(SubscriptionConfirmed::class,1);
        Mail::assertSent(SubscriptionConfirmed::class,fn ($mail) =>
            $mail->hasTo('mariam@example.test') && $mail->subscriberName === 'Mariam');
        $p = $this->getJson('/api/profile')->assertOk()->assertJsonPath('role','student')->assertJsonPath('card.last4','4242')
            ->assertJsonMissingPath('password')->assertJsonMissingPath('passwordHash');
        $raw = DB::table('users')->where('id',$p->json('id'))->first();
        $this->assertTrue(Hash::check($data['password'],$raw->password));
        $this->assertStringNotContainsString('Mariam',$raw->card);
        $this->patchJson('/api/profile',['email'=>'alex@chefshop.example'])->assertUnprocessable();
        $this->patchJson('/api/profile',['name'=>'Mariam Ibrahim','preferences'=>['audio'=>true]])->assertOk();
        Mail::assertSent(SubscriptionConfirmed::class,1);
        $this->patchJson('/api/profile',['preferences'=>['newsletter'=>false]])->assertOk();
        Mail::assertSent(SubscriptionConfirmed::class,1);
        $this->patchJson('/api/profile',['preferences'=>['newsletter'=>true]])->assertOk();
        Mail::assertSent(SubscriptionConfirmed::class,2);
        $this->getJson('/api/profile')->assertJsonPath('name','Mariam Ibrahim')->assertJsonPath('preferences.newsletter',true);
        $this->postJson('/api/logout')->assertOk();
        $this->postJson('/api/login',['username'=>'mariam','password'=>'bad'])->assertUnauthorized();
        $this->signIn('mariam');
        $this->deleteJson('/api/profile',['password'=>'bad'])->assertUnprocessable();
        $this->deleteJson('/api/profile',['password'=>'ChefShop@2026'])->assertOk();
        $this->postJson('/api/login',['username'=>'mariam','password'=>'ChefShop@2026'])->assertUnauthorized();
        $this->assertSoftDeleted('users',['id'=>$p->json('id')]);
    }

    public function test_administrator_can_suspend_an_account(): void
    {
        $this->signIn('admin');
        $this->patchJson('/api/users/admin-1/access',['role'=>'student','active'=>false])->assertUnprocessable();
        $this->patchJson('/api/users/student-1/access',['role'=>'student','active'=>false])->assertOk();
        $this->postJson('/api/logout')->assertOk();
        $this->postJson('/api/login',['username'=>'alex','password'=>'ChefShop@2026'])->assertUnauthorized();
    }
}
