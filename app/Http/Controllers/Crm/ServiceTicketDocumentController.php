<?php

namespace App\Http\Controllers\Crm;

use App\Enums\ServiceTicketStatus;
use App\Enums\ServiceTicketType;
use App\Http\Controllers\Controller;
use App\Models\ServiceTicket;
use App\Services\ServiceTickets\ServiceSlipPhotos;
use App\Services\ServiceTickets\ServiceTicketDocument;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * S14 prints (spec screen 11): the intake receipt (workshop repairs with a client, every status) and the handover slip
 * (from ready); ?pdf=1 downloads the PDF. ServiceTicketPolicy::print (out of scope = 404). Pre-sale tests and visits
 * get neither (Q11). Handover slip photos are served from the private disk to whoever may see the ticket.
 */
class ServiceTicketDocumentController extends Controller
{
    public function receipt(Request $request, ServiceTicket $ticket): Response
    {
        $this->authorizePrint($ticket);

        return $request->boolean('pdf') ? ServiceTicketDocument::pdf($ticket, 'receipt') : response(ServiceTicketDocument::render($ticket, 'receipt'));
    }

    public function handover(Request $request, ServiceTicket $ticket): Response
    {
        $this->authorizePrint($ticket);
        abort_unless(in_array($ticket->status, [ServiceTicketStatus::Ready, ServiceTicketStatus::Closed], true), 404);

        return $request->boolean('pdf') ? ServiceTicketDocument::pdf($ticket, 'handover') : response(ServiceTicketDocument::render($ticket, 'handover'));
    }

    public function photo(ServiceTicket $ticket, int $attachment): Response
    {
        Gate::authorize('view', $ticket);
        $photo = ServiceSlipPhotos::find($ticket, $attachment);
        abort_if($photo === null, 404);

        $disk = Storage::disk($photo->disk);
        abort_unless($disk->exists($photo->path), 404);

        return $disk->response($photo->path, $photo->original_name, [
            'Content-Type' => $photo->mime ?? 'application/octet-stream',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ], 'inline');
    }

    private function authorizePrint(ServiceTicket $ticket): void
    {
        Gate::authorize('print', $ticket);
        abort_unless($ticket->type === ServiceTicketType::Repair && $ticket->company_id !== null, 404);
    }
}
