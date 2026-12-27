<?php

namespace App\Services;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class MandaditosRateCalculator
{
    public const AMOUNTS = [2500, 3000, 3500, 4000, 4500];
    public const FACTORS = ['products', 'stores', 'wait_minutes', 'weight_grams', 'volume_cm3', 'fragile', 'urgent'];

    public function normalizeRules(array $rules): array
    {
        $input = Validator::make($rules, [
            'weights' => 'required|array:'.implode(',', self::FACTORS),
            ...array_fill_keys(array_map(fn ($key) => 'weights.'.$key, self::FACTORS), 'required|integer|min:0|max:10000'),
            'minimum_scores' => 'required|array|list|size:4',
            'minimum_scores.*' => 'required|integer|min:1|max:1000000000000',
        ])->validate();
        $scores = array_map('intval', $input['minimum_scores']);
        $sorted = $scores;
        sort($sorted, SORT_NUMERIC);
        if ($sorted !== $scores || count(array_unique($scores)) !== 4) {
            throw ValidationException::withMessages(['minimum_scores' => 'Se requieren cuatro umbrales crecientes y distintos.']);
        }
        return ['weights' => array_map(fn ($key) => (int) $input['weights'][$key], array_combine(self::FACTORS, self::FACTORS)), 'minimum_scores' => $scores];
    }

    public function calculate(array $facts, ?array $rules, bool $fixedBusiness): array
    {
        if ($fixedBusiness) {
            return ['kind' => 'registered_business', 'score' => null, 'amount_cents' => self::AMOUNTS[0], 'facts' => []];
        }
        if ($rules === null) {
            abort(409, 'BUSINESS_DECISION_REQUIRED');
        }
        $validated = Validator::make($facts, [
            'products' => 'required|integer|min:1|max:10000',
            'stores' => 'required|integer|min:1|max:1000',
            'wait_minutes' => 'required|integer|min:0|max:10080',
            'weight_grams' => 'required|integer|min:0|max:1000000',
            'volume_cm3' => 'required|integer|min:0|max:10000000',
            'fragile' => 'required|boolean',
            'urgent' => 'required|boolean',
        ])->validate();
        $score = 0;
        $inputs = [];
        foreach (self::FACTORS as $key) {
            $inputs[$key] = (int) $validated[$key];
            $score += $inputs[$key] * $rules['weights'][$key];
        }
        $tier = count(array_filter($rules['minimum_scores'], fn ($threshold) => $score >= $threshold));
        return ['kind' => 'complexity', 'score' => $score, 'amount_cents' => self::AMOUNTS[$tier], 'facts' => $inputs];
    }
}
