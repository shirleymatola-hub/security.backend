<?php

namespace App\Services;

use App\Data\IncidentClassificationResult;
use App\Models\Category;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class IncidentCategoryClassifierService
{
    /**
     * @var array<string, array{terms?: array<int, array{term: string, weight: float}>, negative_terms?: array<int, array{term: string, weight: float}>}>
     */
    private array $rules;

    /**
     * @var array<int, string>
     */
    private array $negations;

    private int $negationWindow;

    private float $minConfidence;

    private float $minMargin;

    private float $confidenceDivisor;

    private int $maxDescriptionLength;

    public function __construct()
    {
        $config = config('incident_classification', []);

        $this->rules = $config['categories'] ?? [];
        $this->negations = array_map(
            fn (string $term): string => $this->normalize($term),
            $config['negations'] ?? []
        );
        $this->negationWindow = max(1, (int) ($config['negation_window'] ?? 4));
        $this->minConfidence = (float) ($config['min_confidence'] ?? 0.72);
        $this->minMargin = (float) ($config['min_margin'] ?? 0.18);
        $this->confidenceDivisor = max(0.1, (float) ($config['confidence_divisor'] ?? 5.0));
        $this->maxDescriptionLength = max(1, (int) ($config['max_description_length'] ?? 5000));
    }

    public function classify(?string $description): IncidentClassificationResult
    {
        $categories = Category::query()
            ->where('is_active', true)
            ->whereIn('slug', array_keys($this->rules))
            ->get(['id', 'name', 'slug']);

        return $this->classifyAgainst($description, $categories);
    }

    /**
     * @param Collection<int, mixed> $categories
     */
    public function classifyAgainst(?string $description, Collection $categories): IncidentClassificationResult
    {
        $text = $this->normalize($description);

        if ($text === '') {
            return IncidentClassificationResult::insufficient('insufficient_description');
        }

        if (mb_strlen($text) > $this->maxDescriptionLength) {
            $text = mb_substr($text, 0, $this->maxDescriptionLength);
        }

        $availableCategories = $categories->keyBy(function (mixed $category): string {
            return (string) $this->categoryValue($category, 'slug');
        });

        $scores = [];
        $matchedTerms = [];

        foreach ($this->rules as $slug => $rule) {
            if (! $availableCategories->has($slug)) {
                continue;
            }

            [$score, $matched] = $this->scoreRule($text, $rule);

            if ($score <= 0) {
                continue;
            }

            $scores[$slug] = $score;
            $matchedTerms[$slug] = $matched;
        }

        if ($scores === []) {
            return IncidentClassificationResult::insufficient('no_match');
        }

        arsort($scores);

        $slugs = array_keys($scores);
        $topSlug = (string) $slugs[0];
        $topScore = (float) $scores[$topSlug];
        $secondScore = isset($slugs[1]) ? (float) $scores[$slugs[1]] : 0.0;

        $confidence = min(1.0, $topScore / $this->confidenceDivisor);
        $secondConfidence = min(1.0, $secondScore / $this->confidenceDivisor);

        $ambiguous = $secondScore > 0
            && ($confidence - $secondConfidence) < $this->minMargin;

        $assignable = ! $ambiguous && $confidence >= $this->minConfidence;

        $topCategory = $availableCategories->get($topSlug);

        $candidates = [];
        foreach (array_slice($scores, 0, 3, true) as $slug => $score) {
            $category = $availableCategories->get($slug);
            if (! $category) {
                continue;
            }

            $candidates[] = [
                'category_id' => (int) $this->categoryValue($category, 'id'),
                'name' => (string) $this->categoryValue($category, 'name'),
                'slug' => (string) $slug,
                'score' => round((float) $score, 3),
                'confidence' => round(min(1.0, (float) $score / $this->confidenceDivisor), 3),
            ];
        }

        return new IncidentClassificationResult(
            categoryId: $assignable ? (int) $this->categoryValue($topCategory, 'id') : null,
            categoryName: $assignable ? (string) $this->categoryValue($topCategory, 'name') : null,
            categorySlug: $assignable ? $topSlug : null,
            confidence: $confidence,
            score: $topScore,
            ambiguous: $ambiguous,
            assignable: $assignable,
            candidates: $candidates,
            matchedTerms: $matchedTerms[$topSlug] ?? [],
            reason: $assignable ? 'classified' : ($ambiguous ? 'ambiguous' : 'low_confidence'),
        );
    }

    public function normalize(?string $value): string
    {
        $value = preg_replace('/\[audio:[^\]]+\]/iu', ' ', (string) $value) ?? '';
        $value = mb_strtolower(trim($value), 'UTF-8');
        $value = Str::ascii($value);
        $value = preg_replace('/[^a-z0-9]+/u', ' ', $value) ?? '';
        $value = preg_replace('/\s+/u', ' ', $value) ?? '';

        return trim($value);
    }

    /**
     * @param array{terms?: array<int, array{term: string, weight: float}>, negative_terms?: array<int, array{term: string, weight: float}>} $rule
     * @return array{0: float, 1: array<int, string>}
     */
    private function scoreRule(string $text, array $rule): array
    {
        $terms = $rule['terms'] ?? [];

        usort($terms, function (array $left, array $right): int {
            return mb_strlen($this->normalize($right['term'] ?? '')) <=> mb_strlen($this->normalize($left['term'] ?? ''));
        });

        $score = 0.0;
        $matched = [];
        $spans = [];

        foreach ($terms as $entry) {
            $term = $this->normalize($entry['term'] ?? '');

            if ($term === '' || in_array($term, $matched, true)) {
                continue;
            }

            foreach ($this->findMatches($text, $term) as [$offset, $length]) {
                if ($this->overlaps($offset, $length, $spans) || $this->isNegated($text, $offset)) {
                    continue;
                }

                $spans[] = [$offset, $offset + $length];
                $score += (float) ($entry['weight'] ?? 1.0);
                $matched[] = $term;

                break;
            }
        }

        foreach ($rule['negative_terms'] ?? [] as $entry) {
            $term = $this->normalize($entry['term'] ?? '');

            if ($term === '') {
                continue;
            }

            foreach ($this->findMatches($text, $term) as [$offset, $length]) {
                if ($this->isNegated($text, $offset)) {
                    continue;
                }

                $score -= (float) ($entry['weight'] ?? 1.0);

                break;
            }
        }

        return [max(0.0, $score), $matched];
    }

    /**
     * @return array<int, array{0: int, 1: int}>
     */
    private function findMatches(string $text, string $term): array
    {
        $pattern = '/(?<![a-z0-9])' . preg_quote($term, '/') . '(?![a-z0-9])/';

        if (preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE) === false) {
            return [];
        }

        return array_map(
            static fn (array $match): array => [(int) $match[1], strlen($match[0])],
            $matches[0]
        );
    }

    /**
     * @param array<int, array{0: int, 1: int}> $spans
     */
    private function overlaps(int $offset, int $length, array $spans): bool
    {
        $end = $offset + $length;

        foreach ($spans as [$start, $finish]) {
            if ($offset < $finish && $end > $start) {
                return true;
            }
        }

        return false;
    }

    private function isNegated(string $text, int $offset): bool
    {
        $before = substr($text, 0, $offset);
        $words = preg_split('/\s+/u', trim($before), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $window = array_slice($words, -$this->negationWindow);

        return array_intersect($window, $this->negations) !== [];
    }

    private function categoryValue(mixed $category, string $key): mixed
    {
        if (is_array($category)) {
            return $category[$key] ?? null;
        }

        return $category->{$key} ?? null;
    }
}
