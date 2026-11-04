<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Str;

abstract class Controller
{
    /**
     * A filter from the query string, or null when it is missing or not one of $allowed
     * (a hand-edited or stale link then shows everything instead of an empty list).
     *
     * @param  list<string>  $allowed
     */
    protected function filter(Request $request, string $key, array $allowed): ?string
    {
        $value = $request->query($key);

        return is_string($value) && in_array($value, $allowed, true) ? $value : null;
    }

    /**
     * The page to go back to after an action (the list the user opened the draft from),
     * sent as "return_to". Only pages of this app are accepted, so it can't be abused
     * to redirect somewhere else.
     */
    protected function returnTo(Request $request): ?string
    {
        $url = $request->input('return_to');
        $root = url('/');

        if (! is_string($url)) {
            return null;
        }

        return $url === $root || Str::startsWith($url, [$root.'/', $root.'?', $root.'#']) ? $url : null;
    }

    protected function searchTerm(Request $request): ?string
    {
        $term = $request->query('q');

        return is_string($term) && trim($term) !== '' ? trim($term) : null;
    }
}
