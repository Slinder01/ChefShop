<?php

namespace App\Http\Controllers;

use App\Services\Catalog;
use App\Services\ShopIntentClassifier;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

final class ChatController
{
    public function capabilities(): array
    {
        return ['hostedAvailable' => filled(config('services.together.key')) && filled(config('services.together.model'))];
    }

    public function reply(Request $request, ShopIntentClassifier $classifier): array
    {
        $data = $request->validate([
            'message' => 'required|string|max:400',
            'engine' => 'sometimes|in:local,together',
            'productKey' => 'nullable|string|max:48',
        ]);
        $question = $data['message'];
        $engine = 'local';
        $intent = null;
        if (($data['engine'] ?? 'local') === 'together' && $this->capabilities()['hostedAvailable']) {
            $intent = $this->hostedIntent($question);
            if ($intent !== null) {
                $engine = 'together';
            }
        }
        $intent ??= $classifier->predict($question);
        $products = Catalog::all();
        $product = $this->findProduct($products, $question, $data['productKey'] ?? null);
        $links = [];
        $context = null;
        $categories = ['meal' => 'student meals', 'spice' => 'spices and herbs', 'tool' => 'kitchen tools', 'essential' => 'student essentials'];
        if ($product) {
            $context = $product['key'];
            $options = array_map(fn ($o) => $o['label'].' — EGP '.number_format($o['price'], 0), $product['options']);
            $text = ucwords(strtolower($product['name'])).'. '.$product['copy'].' '.implode(' · ', $options).'.';
            $links[] = ['label' => 'View '.ucwords(strtolower($product['name'])), 'path' => '/product/'.$product['key']];
        } elseif (isset($categories[$intent])) {
            $region = $this->region($question);
            $category = $intent;
            $budget = preg_match('/\b(?:under|below|less than)\s+(?:egp\s*)?(\d+(?:\.\d+)?)/i', $question, $m) ? (float) $m[1] : null;
            $matches = array_filter($products, fn ($p) => $p['category'] === $category
                && ($category !== 'meal' || !$region || $p['region'] === $region)
                && ($budget === null || $p['price'] < $budget));
            usort($matches, fn ($a,$b) => $a['price'] <=> $b['price']);
            $text = $matches ? 'Here are some '.$categories[$category].($region && $category === 'meal' ? ' from '.$region : '').', starting with the lowest price.' : 'I found no matching '.$categories[$category].'. Try a different cuisine or price.';
            foreach (array_slice($matches, 0, 3) as $p) {
                $links[] = ['label' => ucwords(strtolower($p['name'])).' · EGP '.number_format($p['price'], 0), 'path' => '/product/'.$p['key']];
            }
            $links[] = ['label' => 'Browse '.$categories[$category], 'path' => '/shop', 'query' => array_filter(['category'=>$category,'region'=>$category === 'meal' ? $region : null])];
        } else {
            [$text, $label, $path] = match ($intent) {
                'fulfillment' => ['At checkout, campus pickup is free at the main campus collection desk. Delivery adds EGP 30 and requires your address. Choose one of the displayed time slots before you place the order.', 'Open my bag', '/cart'],
                'fees' => ['Sign in with your student account and open Fee records. Choose Pay fee on an outstanding invoice. View history lists payments and receipts, including partial payments.', 'Open fee records', '/fees'],
                'payroll' => ['A chef can view their own salary, approved catering allowances and deductions. Accounting can edit the salary schedule and export the monthly JSON report.', 'Open my workspace', match ($request->user()?->role) {'chef'=>'/chef','admin','accounting'=>'/payroll', default=>'/login'}],
                'academy' => ['Explore the Academy to see the training programs and how students prepare food with chef supervision. Student meals are available in the shop.', 'Explore the Academy', '/academy'],
                'account' => ['Create a student account from Sign up. After signing in, open Your profile to change your picture, email and preferences.', 'Open my profile', '/profile'],
                default => ['I can help with menu prices, kitchen tools, spices, uniforms, collection and institute workflows. Try “Greek meals under EGP 150” or “How do I pay a module invoice?”', 'Browse the shop', '/shop'],
            };
            $links[] = ['label' => $label, 'path' => $path];
        }
        return ['text'=>$text,'links'=>$links,'engine'=>$engine,'productKey'=>$context];
    }

    private function region(string $question): ?string
    {
        foreach (['Italy' => 'italy|italian', 'Egypt' => 'egypt|egyptian', 'Greece' => 'greece|greek'] as $name => $pattern) {
            if (preg_match('/\b('.$pattern.')\b/i', $question)) { return $name; }
        }
        return null;
    }

    private function findProduct(array $products, string $question, ?string $previous): ?array
    {
        $words = ShopIntentClassifier::tokens($question);
        $search = ' '.implode(' ', $words).' ';
        foreach ($products as $p) {
            $name = implode(' ', ShopIntentClassifier::tokens($p['name']));
            if (str_contains($search, ' '.$name.' ') || in_array($p['key'], $words, true)) {
                return $p;
            }
        }
        if ($previous && preg_match('/\b(it|its|that dish|that item|the portion|the price)\b/i', $question)
            && preg_match('/\b(cost|costs|price|portion|portions|size|sizes|much|ingredients|options)\b/i', $question)) {
            foreach ($products as $p) { if ($p['key'] === $previous) return $p; }
        }
        return null;
    }

    private function hostedIntent(string $question): ?string
    {
        $labels = [...array_keys(ShopIntentClassifier::EXAMPLES), 'unknown'];
        try {
            $response = Http::withToken(config('services.together.key'))->acceptJson()->connectTimeout(2)->timeout(7)
                ->post('https://api.together.ai/v1/chat/completions', [
                    'model'=>config('services.together.model'), 'temperature'=>0, 'max_tokens'=>80,
                    'messages'=>[
                        ['role'=>'system','content'=>'Classify this ChefShop question. Respond with exactly one of these labels: '.implode(', ', $labels).'. Use unknown for unrelated questions.'],
                        ['role'=>'user','content'=>$question],
                    ],
                ]);
            $choice = $response->successful() ? $response->json('choices.0.message.content') : null;
            return is_string($choice) && in_array(trim($choice), $labels, true) ? trim($choice) : null;
        } catch (ConnectionException) {
            return null;
        }
    }
}
