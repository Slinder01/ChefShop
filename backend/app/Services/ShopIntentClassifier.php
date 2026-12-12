<?php

namespace App\Services;

/** Nearest-neighbour intent classification with TF-IDF vectors and cosine similarity. */
final class ShopIntentClassifier
{
    public const EXAMPLES = [
        'meal' => ['Recommend a student meal', 'What is on the menu for lunch?', 'Which pasta dishes can I order?', 'Egyptian sandwiches to go', 'Greek meals please', 'Italian pizza dinner', 'Show me ready meals'],
        'spice' => ['Shop for herbs and spices', 'Which seasonings can I buy?', 'Where do I find ground spices?', 'Find dried herbs for cooking'],
        'tool' => ['Browse kitchen tools', 'Show cooking utensils', 'Where can I get cookware?', 'Which equipment can I use to cook?'],
        'essential' => ['Buy my student uniform', 'Choose a knife kit', 'Shop student essentials', 'What sizes are chef jackets?'],
        'fulfillment' => ['How does campus pickup work?', 'Where do I collect my order?', 'How much does delivery cost?', 'Choose a time slot at checkout', 'Can you deliver to my address?'],
        'fees' => ['How do I pay a module invoice?', 'Where is my tuition receipt?', 'See my student fees', 'How can I check payment history?'],
        'payroll' => ['Where do chefs see their salary?', 'How are event allowances calculated?', 'Download monthly payroll', 'View my pay and deductions'],
        'academy' => ['Tell me about the culinary academy', 'Explore institute programs', 'How are students trained?', 'Learn about the teaching kitchen'],
        'account' => ['How do I sign up?', 'Edit my account profile', 'Change email or picture', 'How do I log in?'],
    ];

    private const STOP = ['a','about','an','and','are','at','can','do','does','for','from','how','i','in','is','it','me','my','of','on','please','tell','the','their','to','what','where','which','with','you'];

    public static function tokens(string $text): array
    {
        $words = preg_split('/[^a-z0-9]+/', strtolower($text), -1, PREG_SPLIT_NO_EMPTY);
        return array_values(array_diff($words, self::STOP));
    }

    public function predict(string $question): ?string
    {
        $documents = [];
        $frequencies = [];
        foreach (self::EXAMPLES as $label => $phrases) {
            foreach ($phrases as $phrase) {
                $counts = array_count_values(self::tokens($phrase));
                $documents[] = [$label, $counts];
                foreach (array_keys($counts) as $term) {
                    $frequencies[$term] = ($frequencies[$term] ?? 0) + 1;
                }
            }
        }
        $weights = [];
        foreach ($frequencies as $term => $frequency) {
            $weights[$term] = 1 + log((count($documents) + 1) / ($frequency + 1));
        }
        $query = $this->vector(array_count_values(self::tokens($question)), $weights);
        $best = null;
        $bestScore = 0.32;
        foreach ($documents as [$label, $counts]) {
            $vector = $this->vector($counts, $weights);
            $score = 0.0;
            foreach ($query as $term => $value) {
                $score += $value * ($vector[$term] ?? 0);
            }
            if ($score > $bestScore) {
                $best = $label;
                $bestScore = $score;
            }
        }
        return $best;
    }

    private function vector(array $counts, array $weights): array
    {
        $vector = [];
        $squared = 0.0;
        foreach ($counts as $term => $count) {
            // Unknown terms contribute to the norm so unrelated questions can be rejected.
            $vector[$term] = $count * ($weights[$term] ?? 3.5);
            $squared += $vector[$term] ** 2;
        }
        foreach ($vector as $term => $value) {
            $vector[$term] = $value / sqrt($squared);
        }
        return $vector;
    }
}
