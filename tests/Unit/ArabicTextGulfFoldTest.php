<?php

namespace Tests\Unit;

use App\Support\ArabicText;
use PHPUnit\Framework\TestCase;

/** Gulf spellings fold to the plain letters, so "مچبوس" and "مجبوس" are the same word to the search. */
class ArabicTextGulfFoldTest extends TestCase
{
    public function test_the_persian_letters_used_in_gulf_dish_names_fold_to_arabic_ones(): void
    {
        $this->assertSame('مجبوس', ArabicText::normalize('مچبوس'));
        $this->assertSame('كباب', ArabicText::normalize('گباب'));
        $this->assertSame('فيمتو', ArabicText::normalize('ڤيمتو'));
    }

    public function test_the_plain_arabic_spellings_are_untouched_and_the_old_rules_still_apply(): void
    {
        $this->assertSame('مجبوس', ArabicText::normalize('مجبوس'));
        $this->assertSame('ارز', ArabicText::normalize('أرز'));
        $this->assertSame('بيضه', ArabicText::normalize('بيضة'));
    }
}
