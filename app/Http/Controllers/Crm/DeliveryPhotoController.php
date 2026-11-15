<?php

namespace App\Http\Controllers\Crm;

use App\Http\Controllers\Controller;
use App\Models\Delivery;
use App\Services\Documents\DeliveryPhotos;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A signed delivery-note photo from the private disk (S10 F32): deliveries.manage, or the courier who uploaded it
 * while the delivery is in their scope (DeliveryPolicy::viewPhoto); anything else 404/403. Never cached publicly.
 */
class DeliveryPhotoController extends Controller
{
    public function __invoke(Delivery $delivery, int $attachment): StreamedResponse
    {
        $photo = DeliveryPhotos::find($delivery, $attachment);
        abort_if($photo === null, 404);

        Gate::authorize('viewPhoto', [$delivery, $photo]);

        $disk = Storage::disk($photo->disk);
        abort_unless($disk->exists($photo->path), 404);

        return $disk->response($photo->path, $photo->original_name, [
            'Content-Type' => $photo->mime ?? 'application/octet-stream',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ], 'inline');
    }
}
