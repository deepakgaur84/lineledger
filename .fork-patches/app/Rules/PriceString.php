<?php

namespace App\Rules;

use App\Support\PrecisePrice;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * Fork: like {@see MoneyString} but a unit price may carry up to four decimals
 * (0.0125). An empty string passes — pair with `required`/`nullable`.
 */
class PriceString implements ValidationRule
{
    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ((string) $value !== '' && PrecisePrice::tryParse((string) $value) === null) {
            $fail(__('Enter a valid price with up to 4 decimals, e.g. 0.0125.'));
        }
    }
}
