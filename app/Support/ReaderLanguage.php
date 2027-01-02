<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * The language a text written by the server goes out in.
 *
 * The website sends the language it is showing (`Accept-Language: ar` or `en`) with every call; the installed app
 * sends nothing and reads Arabic. A text field is in the reader's language, except one that ends in `_ar`, which is
 * Arabic whoever asks.
 *
 * Only for an HTTP request: a console command has one too, and Symfony makes it say "en-us". A job passes the
 * language itself. Not App::setLocale() either, which would also change the validation messages.
 */
final class ReaderLanguage
{
    /** The language the caller asked for, or null when it did not say. */
    public static function asked(Request $request): ?string
    {
        $header = strtolower(trim((string) $request->header('Accept-Language')));

        return match (true) {
            str_starts_with($header, 'en') => 'en',
            str_starts_with($header, 'ar') => 'ar',
            default => null,
        };
    }

    /** The language to answer in: Arabic unless English was asked for. */
    public static function of(Request $request): string
    {
        return self::asked($request) ?? 'ar';
    }
}
