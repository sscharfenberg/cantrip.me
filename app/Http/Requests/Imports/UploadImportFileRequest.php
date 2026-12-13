<?php

namespace App\Http\Requests\Imports;

use App\Services\ImportFile;
use Illuminate\Foundation\Http\FormRequest;

/**
 * An import file sent ahead of its import, for the collection and the deck
 * import alike: any file up to `cantrip.csv_upload.max_bytes`. Whether it
 * is text, a table or a deck list is the upload's own check, since that
 * needs the content ({@see ImportFile}).
 */
class UploadImportFileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        $maxKb = (int) ceil(self::maxBytes() / 1024);

        return [
            'file' => ['required', 'file', "max:{$maxKb}"],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'file.max' => __('validation.custom.file.max', ['max' => round(self::maxBytes() / (1024 * 1024), 1)]),
        ];
    }

    /** The upload's content as clean text, or null when it is no text ({@see ImportFile::normalize()}). */
    public function content(): ?string
    {
        return ImportFile::normalize((string) file_get_contents($this->file('file')->getRealPath()));
    }

    private static function maxBytes(): int
    {
        return (int) config('cantrip.csv_upload.max_bytes');
    }
}
