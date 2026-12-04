<?php

namespace Modules\WorkHours\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Modules\WorkHours\Models\BoardJob;
use Modules\WorkHours\Models\PaperSheet;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Serves an uploaded scan or photo from the private disk, after checking the same ability
 * as the page it belongs to. The type comes from the stored file's extension, which was set
 * from the file's content when it was saved; the uploaded file's name is never sent back.
 */
class UploadController extends Controller
{
    private const TYPES = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
        'heic' => 'image/heic',
    ];

    public function __invoke(string $kind, int $id): StreamedResponse
    {
        $path = match ($kind) {
            'paper-sheet' => $this->paperSheetScan($id),
            'board-photo' => $this->boardPhoto($id),
            default => abort(404),
        };

        $type = self::TYPES[strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? null;
        $disk = Storage::disk('local');
        abort_if($type === null || ! $disk->exists($path), 404);

        return response()->stream(function () use ($disk, $path) {
            $stream = $disk->readStream($path);
            if (is_resource($stream)) {
                fpassthru($stream);
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => $type,
            'Content-Disposition' => 'inline',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function paperSheetScan(int $id): string
    {
        Gate::authorize('manage-paper-sheets');

        $path = PaperSheet::query()->find($id)?->scan_path;
        abort_if($path === null, 404);

        return $path;
    }

    /** A missing job is refused like one the user may not see, so the id tells nothing. */
    private function boardPhoto(int $id): string
    {
        $job = BoardJob::query()->find($id);
        abort_unless($job !== null && Gate::allows('view-board-photo', $job), 403);

        $path = $job->claim_photo_path;
        abort_if($path === null, 404);

        return $path;
    }
}
