<?php

namespace App\Http\Middleware;

use App\Enums\Locale;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ConfigureLocale
{
    /**
     * The first language of the browser's `Accept-Language` list, in its
     * order of preference (the `q` weight, ties in the order given), that
     * the app speaks — the default locale when it speaks none. A language
     * the browser refuses (`q=0`) or whose weight is malformed or above 1
     * is skipped;
     * a region (`en-GB`) counts as its language.
     */
    private function parseHttpLocale(Request $request): string
    {
        $entries = [];
        foreach (explode(',', (string) $request->server('HTTP_ACCEPT_LANGUAGE')) as $position => $entry) {
            $parts = explode(';', $entry);
            $language = strtolower(explode('-', trim($parts[0]))[0]);
            $weight = 1.0;
            foreach (array_slice($parts, 1) as $parameter) {
                [$key, $value] = array_pad(explode('=', trim($parameter), 2), 2, null);
                if (trim($key) === 'q') {
                    $weight = is_numeric($value) && (float) $value <= 1 ? (float) $value : 0.0;
                }
            }
            if ($language !== '' && $weight > 0) {
                $entries[] = ['language' => $language, 'weight' => $weight, 'position' => $position];
            }
        }

        usort($entries, fn (array $a, array $b): int => [$b['weight'], $a['position']] <=> [$a['weight'], $b['position']]);
        foreach ($entries as $entry) {
            if (Locale::tryFrom($entry['language']) !== null) {
                return $entry['language'];
            }
        }

        return config('app.locale');
    }

    /**
     * @function handle the request
     */
    public function handle(Request $request, Closure $next): mixed
    {
        $user = Auth::user();
        $sessionLocale = session('locale');
        $browserLocale = $this->parseHttpLocale($request);
        if ($user) { // use locale from database
            app()->setLocale($user->locale->value);
        } elseif ($sessionLocale) { // use session locale
            app()->setLocale($sessionLocale);
        } else { // use browser locale
            session(['locale' => $browserLocale]);
            app()->setLocale($browserLocale);
        }

        return $next($request);
    }
}
