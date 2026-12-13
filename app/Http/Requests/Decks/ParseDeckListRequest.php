<?php

namespace App\Http\Requests\Decks;

use App\Enums\CardFormat;
use App\Services\TempUploads;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Validates a deck list before it is parsed and resolved: a paste (`text`),
 * or a deck list file this session uploaded (`filename`).
 *
 * Read-only endpoint, but each line costs lookups, so the list is bounded:
 * {@see self::MAX_CHARS} characters and {@see self::MAX_LINES} non-blank
 * lines — a 250-card list with headers fits with room to spare. An upload
 * is held to the same bounds ({@see limitError()}).
 */
class ParseDeckListRequest extends FormRequest
{
    public const MAX_CHARS = 20000;

    public const MAX_LINES = 500;

    /** The uploaded list's content, read once by {@see after()}. */
    private ?string $uploadedText = null;

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, array<mixed>>
     */
    public function rules(): array
    {
        return [
            'format' => ['required', 'string', Rule::enum(CardFormat::class)],
            'text' => ['required_without:filename', 'string', 'max:'.self::MAX_CHARS],
            'filename' => ['required_without:text', 'prohibits:text', 'string', 'regex:/^[a-f0-9\-]{36}\.csv$/'],
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $filename = $this->input('filename');
                if (is_string($filename)) {
                    $this->uploadedText = TempUploads::read($this, $filename);
                    if ($this->uploadedText === null) {
                        $validator->errors()->add('filename', __('validation.custom.file.not_found'));

                        return;
                    }
                }

                $error = self::limitError($this->listText());
                if ($error !== null) {
                    $validator->errors()->add(is_string($filename) ? 'filename' : 'text', $error);
                }
            },
        ];
    }

    /** The list to parse: the paste, or the uploaded file's content. */
    public function listText(): string
    {
        return $this->uploadedText ?? (string) $this->input('text');
    }

    /**
     * Why a list is too long to parse, or null when it fits: more than
     * {@see self::MAX_CHARS} characters or {@see self::MAX_LINES} non-blank lines.
     */
    public static function limitError(string $text): ?string
    {
        if (mb_strlen($text) > self::MAX_CHARS) {
            return __('validation.custom.deck_list.too_long', ['max' => self::MAX_CHARS]);
        }

        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
        $nonBlank = count(array_filter($lines, fn (string $line): bool => trim($line) !== ''));
        if ($nonBlank > self::MAX_LINES) {
            return __('validation.custom.deck_list.too_many_lines', ['max' => self::MAX_LINES]);
        }

        return null;
    }
}
