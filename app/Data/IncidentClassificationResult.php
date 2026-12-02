<?php

namespace App\Data;

final readonly class IncidentClassificationResult
{
    /**
     * @param array<int, array{category_id: int, name: string, slug: string, score: float, confidence: float}> $candidates
     * @param array<int, string> $matched_terms
     */
    public function __construct(
        public ?int $categoryId,
        public ?string $categoryName,
        public ?string $categorySlug,
        public float $confidence,
        public float $score,
        public bool $ambiguous,
        public bool $assignable,
        public array $candidates = [],
        public array $matchedTerms = [],
        public ?string $reason = null,
    ) {
    }

    public static function insufficient(string $reason = 'insufficient_description'): self
    {
        return new self(
            categoryId: null,
            categoryName: null,
            categorySlug: null,
            confidence: 0.0,
            score: 0.0,
            ambiguous: false,
            assignable: false,
            reason: $reason,
        );
    }

    public function toArray(): array
    {
        return [
            'category_id' => $this->categoryId,
            'category_name' => $this->categoryName,
            'category_slug' => $this->categorySlug,
            'confidence' => round($this->confidence, 3),
            'score' => round($this->score, 3),
            'ambiguous' => $this->ambiguous,
            'assignable' => $this->assignable,
            'matched_terms' => $this->matchedTerms,
            'candidates' => $this->candidates,
            'reason' => $this->reason,
        ];
    }
}
