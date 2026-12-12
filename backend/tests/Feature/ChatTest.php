<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ChatTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Http::preventStrayRequests();
        config(['services.together.key'=>null, 'services.together.model'=>null]);
    }

    public function test_local_answers_use_catalog_regions_prices_and_follow_up_context(): void
    {
        $this->getJson('/api/chat/options')->assertOk()->assertJsonPath('hostedAvailable', false);
        $answers = $this->postJson('/api/chat', ['message'=>'Greek meals under EGP 150'])->assertOk()
            ->assertJsonPath('engine', 'local')->json('links');
        $this->assertNotEmpty(array_filter($answers, fn ($row) => $row['path'] === '/product/spanakopita'));
        $this->assertSame('Greece', end($answers)['query']['region']);
        $this->assertFalse(in_array('/product/alfredo', array_column($answers, 'path')));

        $this->postJson('/api/chat', ['message'=>'Tell me about Alfredo'])->assertOk()
            ->assertJsonPath('productKey','alfredo')->assertSee('EGP 160');
        $this->postJson('/api/chat', ['message'=>'What does it cost?', 'productKey'=>'alfredo'])->assertOk()
            ->assertSee('EGP 200')->assertJsonPath('links.0.path','/product/alfredo');
        Http::assertNothingSent();
    }

    public function test_fee_and_fulfillment_help_and_unknown_queries(): void
    {
        $this->postJson('/api/chat',['message'=>'I want to check my tuition invoice'])->assertOk()->assertJsonPath('links.0.path','/fees');
        $this->postJson('/api/chat',['message'=>'Can I collect my order?'])->assertOk()->assertSee('campus pickup');
        $this->postJson('/api/chat',['message'=>'quantum quasars orbit nebulae'])->assertOk()->assertSee('I can help with');
        $this->postJson('/api/chat',['message'=>str_repeat('a',401)])->assertUnprocessable();
    }

    public function test_hosted_requires_an_explicit_choice_and_only_receives_the_current_question(): void
    {
        config(['services.together.key'=>'test-secret','services.together.model'=>'classroom-model']);
        $this->getJson('/api/chat/options')->assertOk()->assertJsonPath('hostedAvailable', true)->assertDontSee('test-secret');
        $this->postJson('/api/chat',['message'=>'Menu please'])->assertOk()->assertJsonPath('engine','local');
        Http::assertNothingSent();
        Http::fake(['https://api.together.ai/v1/chat/completions'=>Http::response(['choices'=>[['message'=>['content'=>'fees']]]])]);
        $this->postJson('/api/chat',['message'=>'My question', 'engine'=>'together','productKey'=>'alfredo'])
            ->assertOk()->assertJsonPath('engine','together')->assertJsonPath('links.0.path','/fees');
        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization','Bearer test-secret')
            && count($r['messages'])===2 && $r['messages'][1]===['role'=>'user','content'=>'My question']
            && !str_contains($r->body(),'alfredo'));
    }

    public function test_unavailable_provider_falls_back_to_local_help(): void
    {
        config(['services.together.key'=>'test-secret','services.together.model'=>'classroom-model']);
        Http::fake(['*'=>Http::response([],503)]);
        $this->postJson('/api/chat',['message'=>'How does delivery work?', 'engine'=>'together'])
            ->assertOk()->assertJsonPath('engine','local')->assertSee('EGP 30');
    }
}
