<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Rules\PasswordEntropy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use ZxcvbnPhp\Zxcvbn;

class EntropyController extends Controller
{
    /**
     * Calculate password entropy using zxcvbn.
     *
     * Provides a server-side strength estimate so the frontend can display
     * real-time feedback during registration or password changes.
     * Returns guess count, score (0-4), and estimated offline crack time.
     * Only the first {@see PasswordEntropy::MAX_LENGTH} characters are scored:
     * zxcvbn's cost explodes with length, and a longer password fails the
     * forms' `max` rule anyway.
     */
    public function calculate(Request $request): JsonResponse
    {
        $zxcvbn = new Zxcvbn;
        $password = $request->input('p');
        if (is_string($password) && $password !== '') {
            $entropy = $zxcvbn->passwordStrength(mb_substr($password, 0, PasswordEntropy::MAX_LENGTH));

            return response()->json([
                'guesses' => $entropy['guesses'],
                'score' => $entropy['score'],
                'time' => $entropy['crack_times_seconds']['offline_slow_hashing_1e4_per_second'],
            ]);
        } else {
            return response()->json([], 422);
        }
    }
}
