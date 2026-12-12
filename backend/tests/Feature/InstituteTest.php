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

    public function test_student_can_pay_only_their_own_invoice_and_retry_once(): void
    {
        $this->signIn('alex');
        $this->getJson('/api/bootstrap')->assertJsonCount(2,'data.invoices')->assertJsonPath('data.transactions',[])
            ->assertJsonCount(1,'data.users');
        $this->postJson('/api/transactions',[])->assertForbidden();
        $this->patchJson('/api/users/student-2/access',['role'=>'admin','active'=>true])->assertForbidden();
        $data = ['amount'=>100,'method'=>'Demo card •••• 4242','requestId'=>(string) Str::uuid()];
        $this->postJson('/api/invoices/INV-2026-003/payments',$data)->assertNotFound();
        $this->postJson('/api/invoices/INV-2026-001/payments',[...$data,'method'=>'Campus cash · Demo'])->assertUnprocessable();
        $paid = $this->postJson('/api/invoices/INV-2026-001/payments',$data)->assertCreated()->assertJsonPath('amount',100);
        $this->postJson('/api/invoices/INV-2026-001/payments',$data)->assertOk()->assertJsonPath('receiptId',$paid->json('receiptId'));
        $this->postJson('/api/invoices/INV-2026-001/payments',[...$data,'requestId'=>(string) Str::uuid(),'amount'=>2300.01])->assertUnprocessable();
        $this->assertSame(1,DB::table('payments')->where('invoice_id','INV-2026-001')->count());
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

    public function test_chef_sees_only_own_pay_and_event_allowances(): void
    {
        $this->signIn('nadia');
        $this->getJson('/api/payroll?month=2026-11')->assertOk()->assertJsonCount(1)->assertJsonPath('0.net',16000);
        $this->getJson('/api/bootstrap')->assertJsonCount(1,'data.staff')->assertJsonCount(1,'data.events.0.allowances')
            ->assertJsonPath('data.reports',[])->assertJsonMissingPath('data.events.0.sales');
        $this->postJson('/api/reports',['month'=>'2026-11'])->assertForbidden();
        $this->postJson('/api/events/event-winter/approve')->assertForbidden();
    }

    public function test_reporting_uses_approved_events_and_an_immutable_snapshot(): void
    {
        $this->signIn('accounts');
        $initial = $this->postJson('/api/reports',['month'=>'2026-11'])->assertCreated()->assertJsonCount(3,'rows');
        $this->postJson('/api/events/event-winter/approve')->assertOk();
        $this->postJson('/api/events/event-winter/approve')->assertOk();
        $this->postJson('/api/adjustments',['type'=>'deduction','reason'=>'Training materials','month'=>'2026-11',
            'staffId'=>'chef-nadia','amount'=>300])->assertOk();
        $this->postJson('/api/adjustments',['type'=>'deduction','reason'=>'Too much','month'=>'2026-11',
            'staffId'=>'chef-nadia','amount'=>17000])->assertUnprocessable();
        $pay = collect($this->getJson('/api/payroll?month=2026-11')->assertOk()->json())->firstWhere('staffId','chef-nadia');
        $this->assertEquals(16700,$pay['net']);
        $saved = $this->getJson('/api/bootstrap')->assertOk()->json('data.reports.0');
        $this->assertEquals($initial->json('total'),$saved['total']);
        $this->assertEquals(16000,collect($saved['rows'])->firstWhere('staffId','chef-nadia')['net']);
        $this->getJson('/api/payroll?month=2026-02')->assertOk()->assertJsonCount(3);
    }

    public function test_accounting_can_maintain_ledger_and_create_student_invoices(): void
    {
        $this->signIn('accounts');
        $data = ['date'=>'2026-11-12','department'=>'Kitchen','type'=>'expense','category'=>'ingredients','description'=>'Test basil','amount'=>45];
        $this->postJson('/api/transactions',$data)->assertOk();
        $id = DB::table('transactions')->where('description','Test basil')->value('id');
        $this->patchJson('/api/transactions/'.$id,[...$data,'amount'=>55])->assertOk();
        $this->assertDatabaseHas('transactions',['id'=>$id,'amount'=>55]);
        $this->deleteJson('/api/transactions/'.$id)->assertOk();
        $this->deleteJson('/api/transactions/'.$id)->assertNotFound();
        $this->postJson('/api/invoices',['studentId'=>'student-2','module'=>'Pasta lab','amount'=>120,'due'=>'2026-12-12'])->assertOk();
        $this->postJson('/api/performance',['productKey'=>'alfredo','units'=>2,'unitCost'=>50,'month'=>'2026-11'])->assertUnprocessable();
    }
}
