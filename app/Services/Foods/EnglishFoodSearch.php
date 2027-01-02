<?php

namespace App\Services\Foods;

use App\Models\Food;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Reads a search in everyday English the way the food library writes its names.
 *
 * The library titles a food back to front ("Bread, rye"; "Squash, summer, zucchini"), so every word of the search may
 * be anywhere in the name, in the singular or the plural, and a British word also stands for the library's own
 * (config/food_words.php). Whole words only: "oat" is not in "goat". Food::scopeSearch adds what this finds to the
 * names that hold the search exactly as typed. Arabic is left to ArabicText.
 */
final class EnglishFoodSearch
{
    /** Words that do not say which food it is. */
    private const FILLERS = ['and', 'with', 'of', 'in', 'or', 'the', 'an', 'on', 'for', 'fillet', 'fresh', 'homemade', 'slice', 'piece', 'rasher'];

    private const LONGEST_PHRASE = 4;

    /** More names than anyone pages through; the shortest, which are the plainest foods, are kept. */
    private const MOST = 500;

    /** @var list<list<list<string>>> for each word of the search (or known phrase), the wordings that would do for it */
    private readonly array $parts;

    /** @var list<string> */
    private readonly array $words;

    public function __construct(string $search)
    {
        $this->words = self::split($search);
        $this->parts = $this->parts();
    }

    /**
     * What else to look for, as a whole word, when one word is searched: its singular or plural, and the library's
     * word for it.
     *
     * @return list<string>
     */
    public function otherSpellings(): array
    {
        if (count($this->words) !== 1 || $this->parts === []) {
            return [];
        }

        $single = array_filter($this->parts[0], fn (array $wording) => count($wording) === 1);

        return array_values(array_diff(array_unique(array_merge(...array_map(fn (array $wording) => self::forms($wording[0]), $single))), $this->words));
    }

    /**
     * The foods whose name has every word. `titled`: the name opens with one of them, which is how the library names
     * the food itself ("Rice, brown" for "brown rice"); `mentioned`: the others ("Snacks, brown rice chips").
     *
     * @return array{titled: list<int>, mentioned: list<int>}
     */
    public function foods(): array
    {
        $found = ['titled' => [], 'mentioned' => []];

        // One word, which the library says in one word too, is a plain match: otherSpellings() is enough.
        if ($this->parts === [] || (count($this->words) === 1 && array_all($this->parts[0], fn (array $wording) => count($wording) === 1))) {
            return $found;
        }

        $names = Food::query()->where($this->mayHold(...))->orderByRaw('LENGTH(name_en)')->limit(self::MOST)->toBase()->pluck('name_en', 'id')
            ->map(fn (string $name) => Str::lower(Str::ascii($name)));

        // The last word may be half typed, but only while no name has it whole: "boiled egg" is not an eggplant.
        foreach ([false, true] as $halfTyped) {
            $holds = $this->patterns($halfTyped);
            $matches = $names->filter(fn (string $name) => array_all($holds, fn (array $wordings) => array_any($wordings, fn (array $all) => array_all($all, fn (string $word) => preg_match("/{$word}/u", $name) === 1))));

            if ($matches->isNotEmpty()) {
                $opening = '/^(?:'.implode('|', array_merge(...array_merge(...$holds))).')/u';
                [$titled, $mentioned] = $matches->partition(fn (string $name) => preg_match($opening, $name) === 1);

                return ['titled' => $titled->keys()->all(), 'mentioned' => $mentioned->keys()->all()];
            }
        }

        return $found;
    }

    /** The names that could match, cheaply: the exact check is foods()'s. */
    private function mayHold(Builder $query): void
    {
        foreach ($this->parts as $wordings) {
            $query->where(function (Builder $any) use ($wordings) {
                foreach ($wordings as $wording) {
                    $any->orWhere(function (Builder $all) use ($wording) {
                        foreach ($wording as $word) {
                            $all->where(function (Builder $either) use ($word) {
                                foreach (self::forms($word) as $form) {
                                    $either->orWhere('name_en', 'like', '%'.rtrim($form, '%').'%');
                                }
                            });
                        }
                    });
                }
            });
        }
    }

    /** @return list<list<list<string>>> parts(), each word as the pattern that finds it in a name */
    private function patterns(bool $halfTyped): array
    {
        $typedLast = $halfTyped ? $this->words[array_key_last($this->words)] : null;

        return array_map(fn (array $wordings) => array_map(fn (array $wording) => array_map(
            fn (string $word) => '(?<![a-z0-9])(?:'.implode('|', array_map(fn (string $form) => preg_quote($form, '/'), self::forms($word))).')'.($word === $typedLast ? '' : '(?![a-z0-9])'),
            $wording,
        ), $wordings), $this->parts);
    }

    /** @return list<list<list<string>>> */
    private function parts(): array
    {
        $parts = [];
        $left = $this->words;

        while ($left !== []) {
            $taken = min(self::LONGEST_PHRASE, count($left));
            while ($taken > 1 && ! isset(self::library()[self::key(array_slice($left, 0, $taken))])) {
                $taken--;
            }

            $words = array_splice($left, 0, $taken);
            if ($taken > 1 || ! in_array(Str::singular($words[0]), self::FILLERS, true)) {
                $parts[] = [$words, ...(self::library()[self::key($words)] ?? [])];
            }
        }

        return $parts;
    }

    /** @return array<string, list<list<string>>> config/food_words.php, by the key a search is looked up with */
    private static function library(): array
    {
        return once(fn () => collect(config('food_words'))->mapWithKeys(fn ($wordings, $typed) => [
            self::key(self::split((string) $typed)) => array_map(self::split(...), (array) $wordings),
        ])->all());
    }

    /** @param  list<string>  $words */
    private static function key(array $words): string
    {
        return implode(' ', array_map(Str::singular(...), $words));
    }

    /** @return list<string> the words of a text in Latin letters, small and without accents; none for a text with Arabic in it */
    private static function split(string $text): array
    {
        if (preg_match('/\p{Arabic}/u', $text) === 1) {
            return [];
        }

        // A single letter is half a word at most ("goat's", "rye b").
        return array_values(array_filter(preg_split('/[^a-z0-9%]+/', Str::lower(Str::ascii($text))), fn (string $word) => strlen($word) > 1 || ctype_digit($word)));
    }

    /** @return list<string> */
    private static function forms(string $word): array
    {
        $singular = Str::singular($word);

        return array_values(array_unique([$word, $singular, Str::plural($singular)]));
    }
}
