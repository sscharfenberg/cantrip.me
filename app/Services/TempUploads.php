<?php

namespace App\Services;

use App\Jobs\CleanupTempUploads;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * CSV uploads waiting on the `tmp` disk for their import.
 *
 * An upload belongs to the session that sent it: its name is kept in that
 * session, and only that session can import it. An import claims the file
 * by renaming it before reading it, so a second submit of the same upload
 * (a double click, a resent request) finds nothing to import instead of
 * importing every row twice. The import deletes the claimed file when it is
 * done; {@see CleanupTempUploads} removes whatever is left. A file the import
 * refuses as invalid is handed back, see {@see import()}.
 */
class TempUploads
{
    private const SESSION_KEY = 'csv_uploads';

    /**
     * Store an upload and remember it for this session.
     *
     * @return string the name the client sends back with the import
     */
    public static function store(Request $request, string $content): string
    {
        $filename = Str::uuid().'.csv';
        Storage::disk('tmp')->put($filename, $content);
        $request->session()->push(self::SESSION_KEY, $filename);

        return $filename;
    }

    /**
     * Run an import on an upload of this session.
     *
     * The upload is claimed first ({@see claim()}). When the import refuses
     * the file — missing headers, unparseable, the wrong source picked — it
     * is handed back to the session under its old name, so the user can fix
     * the form and submit the same upload again instead of uploading anew.
     *
     * @template T
     *
     * @param  Closure(string): T  $import  receives the claimed file's name
     * @return T
     *
     * @throws ValidationException when this session has no such upload, or
     *                             the import refuses the file
     */
    public static function import(Request $request, string $filename, Closure $import): mixed
    {
        $claimed = self::claim($request, $filename);
        if ($claimed === null) {
            throw ValidationException::withMessages([
                'filename' => [__('validation.custom.file.not_found')],
            ]);
        }

        try {
            return $import($claimed);
        } catch (ValidationException $refused) {
            if (Storage::disk('tmp')->move($claimed, $filename)) {
                $request->session()->push(self::SESSION_KEY, $filename);
            }
            throw $refused;
        }
    }

    /**
     * Take an upload of this session for import.
     *
     * @return string|null the claimed file's name on the `tmp` disk, or null
     *                     when this session has no such upload (any more)
     */
    public static function claim(Request $request, string $filename): ?string
    {
        $uploads = $request->session()->get(self::SESSION_KEY, []);
        if (! in_array($filename, $uploads, true)) {
            return null;
        }

        $request->session()->put(self::SESSION_KEY, array_values(array_diff($uploads, [$filename])));

        $claimed = $filename.'.'.Str::random(12).'.importing';
        $disk = Storage::disk('tmp');
        if (! $disk->exists($filename) || ! $disk->move($filename, $claimed)) {
            return null;
        }

        return $claimed;
    }
}
