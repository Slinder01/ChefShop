<?php

namespace Tests\Feature;

use App\Mail\SubscriptionConfirmed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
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

    private function checkout(): array
    {
        return ['items'=>[['productKey'=>'alfredo','option'=>'Regular · 1 serving','qty'=>2,'price'=>1]],
            'contact'=>['name'=>'Guest Tester','email'=>'guest@example.test','phone'=>'01012345678','address'=>''],
            'fulfillment'=>'pickup','slot'=>'Today · 12:30–13:00','payment'=>'Pay on pickup','requestId'=>(string) Str::uuid()];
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

    public function test_guest_checkout_reprices_the_cart_and_guards_the_receipt(): void
    {
        $this->getJson('/api/bootstrap')->assertOk();
        $data = $this->checkout();
        $order = $this->postJson('/api/orders',$data)->assertCreated()->assertJsonPath('total',320)->assertJsonPath('items.0.price',160)
            ->assertJsonPath('userId',null);
        $this->postJson('/api/orders',$data)->assertOk()->assertJsonPath('id',$order->json('id'));
        $this->getJson('/api/orders/'.$order->json('id'))->assertOk();
        $this->assertDatabaseCount('orders',1);
        $this->assertStringNotContainsString('Guest Tester',DB::table('orders')->value('contact'));
        $this->postJson('/api/logout')->assertOk();
        $this->getJson('/api/orders/'.$order->json('id'))->assertNotFound();
        $this->getJson('/api/bootstrap')->assertJsonPath('data.orders',[]);
    }

    public function test_checkout_validates_variant_limits_delivery_address_and_slot(): void
    {
        $this->signIn('alex');
        $data = $this->checkout();
        $this->postJson('/api/orders',[...$data,'items'=>[['productKey'=>'alfredo','option'=>'missing','qty'=>1]]])->assertUnprocessable();
        $this->postJson('/api/orders',[...$data,'items'=>[$data['items'][0],$data['items'][0]]])->assertUnprocessable();
        $this->postJson('/api/orders',[...$data,'fulfillment'=>'delivery'])->assertUnprocessable();
        $data['contact']['address'] = '2 Campus Road';
        $data['slot'] = 'Today · 14:00–16:00';
        $this->postJson('/api/orders',[...$data,'fulfillment'=>'delivery','payment'=>'Pay on delivery'])->assertCreated()->assertJsonPath('total',350);
    }
}
