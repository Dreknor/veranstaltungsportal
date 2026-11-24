<?php

namespace App\Http\Controllers;

use App\Models\Booking;
use App\Models\BookingItem;
use App\Models\DiscountCode;
use App\Models\Event;
use App\Models\TicketType;
use App\Models\User;
use App\Services\BookingWorkflowService;
use App\Services\PayPalService;
use App\Services\TicketPdfService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class BookingController extends Controller
{
    public function create(Request $request, Event $event)
    {
        // Redirect to external booking page for external events
        if ($event->isExternal()) {
            if ($event->external_booking_url) {
                return redirect()->away($event->external_booking_url);
            }

            return redirect()->route('events.show', $event->slug)
                ->with('error', 'Diese Veranstaltung wird extern verwaltet.');
        }

        // Check if event is cancelled
        if ($event->is_cancelled) {
            return redirect()->route('events.show', $event->slug)
                ->with('error', 'Diese Veranstaltung wurde abgesagt und kann nicht mehr gebucht werden.');
        }

        // Wartelisten-Nachrücker: persönlicher Link mit reservierten Plätzen
        $waitlistClaim = app(\App\Services\WaitlistService::class)->findClaim($event, $request->query('waitlist'));
        if ($request->filled('waitlist') && ! $waitlistClaim) {
            session()->flash('warning', 'Ihre Reservierung von der Warteliste ist abgelaufen oder bereits eingelöst.');
        }
        if ($waitlistClaim) {
            app()->instance('waitlist.claim', $waitlistClaim);
        }

        // Get available ticket types
        $ticketTypes = $event->ticketTypes()
            ->where('is_available', true)
            ->get()
            ->filter(function ($ticket) {
                return $ticket->isOnSale() && $ticket->availableQuantity() > 0;
            });

        if ($ticketTypes->isEmpty() && $event->ticketTypes()->count() === 0 && $event->price_from !== null) {
            $price = $event->price_from;

            $defaultTicket = TicketType::create([
                'event_id' => $event->id,
                'name' => $price > 0 ? 'Standard-Ticket' : 'Kostenlose Teilnahme',
                'description' => 'Regulärer Zugang zur Veranstaltung',
                'price' => $price,
                'quantity' => $event->max_attendees ?? null,
                'quantity_sold' => 0,
                'is_available' => true,
                'min_per_order' => 1,
                'max_per_order' => $event->max_attendees ? min(10, $event->max_attendees) : 10,
                'sale_start' => null,
                'sale_end' => null,
            ]);

            // Add to collection
            $ticketTypes = collect([$defaultTicket]);
        }

        if ($ticketTypes->isEmpty()) {
            // Check why no tickets are available
            $allTickets = $event->ticketTypes;
            $reasons = [];

            foreach ($allTickets as $ticket) {
                if (! $ticket->is_available) {
                    $reasons[] = "{$ticket->name}: Nicht verfügbar";
                } elseif (! $ticket->isOnSale()) {
                    if ($ticket->sale_start && now()->lt($ticket->sale_start)) {
                        $reasons[] = "{$ticket->name}: Verkauf beginnt am {$ticket->sale_start->format('d.m.Y')}";
                    } elseif ($ticket->sale_end && now()->gt($ticket->sale_end)) {
                        $reasons[] = "{$ticket->name}: Verkauf endete am {$ticket->sale_end->format('d.m.Y')}";
                    }
                } elseif ($ticket->availableQuantity() === 0) {
                    $reasons[] = "{$ticket->name}: Ausverkauft";
                }
            }

            $message = 'Keine Tickets verfügbar.';
            if (! empty($reasons)) {
                $message .= ' Gründe: '.implode(' | ', $reasons);
            }

            return redirect()->route('events.show', $event->slug)
                ->with('error', $message);
        }

        return view('bookings.create', compact('event', 'ticketTypes', 'waitlistClaim'));
    }

    public function store(Request $request, Event $event)
    {
        // External events cannot be booked internally
        if ($event->isExternal()) {
            return redirect()->route('events.show', $event->slug)
                ->with('error', 'Diese Veranstaltung wird extern verwaltet und kann hier nicht gebucht werden.');
        }

        // Check if event is cancelled
        if ($event->is_cancelled) {
            return redirect()->route('events.show', $event->slug)
                ->with('error', 'Diese Veranstaltung wurde abgesagt und kann nicht mehr gebucht werden.');
        }

        // Load organization to check PayPal availability
        $event->load('organization');

        // Reservierte Wartelisten-Plätze der buchenden Person freigeben
        $waitlistClaim = app(\App\Services\WaitlistService::class)->findClaim($event, $request->input('waitlist_token'));
        if ($waitlistClaim) {
            app()->instance('waitlist.claim', $waitlistClaim);
        }

        // Gäste müssen aktiv der Datenschutzerklärung zustimmen.
        // Eingeloggte User haben bei der Registrierung bereits zugestimmt.
        $privacyRule = auth()->check() ? 'nullable' : 'required|accepted';

        // Dynamische Validierung für Organisationsfeld
        $organizationRule = match ($event->organization_field_mode) {
            'required' => 'required|string|max:255',
            'optional' => 'nullable|string|max:255',
            default => 'nullable|string|max:255',
        };

        // Rechnungsadresse nur erforderlich, wenn kostenpflichtige Tickets gewählt wurden
        $selectedTicketIds = collect($request->input('tickets', []))
            ->pluck('ticket_type_id')
            ->filter()
            ->unique()
            ->toArray();
        $hasPaidTickets = ! empty($selectedTicketIds)
            && TicketType::whereIn('id', $selectedTicketIds)->where('price', '>', 0)->exists();
        $billingRule = $hasPaidTickets ? 'required' : 'nullable';

        $request->validate([
            'customer_name' => 'required|string|max:255',
            'customer_email' => 'required|email|max:255',
            'customer_phone' => 'nullable|string|max:50',
            'customer_organization' => $organizationRule,
            'billing_company' => 'nullable|string|max:255',
            'billing_vat_id' => 'nullable|string|max:50',
            'billing_address' => $billingRule.'|string|max:255',
            'billing_postal_code' => $billingRule.'|string|max:20',
            'billing_city' => $billingRule.'|string|max:255',
            'billing_country' => $billingRule.'|string|max:100',
            'tickets' => 'required|array|min:1',
            'tickets.*.ticket_type_id' => 'required|exists:ticket_types,id',
            'tickets.*.quantity' => 'required|integer|min:0',
            'discount_code' => 'nullable|string',
            'payment_method' => 'nullable|string|in:invoice,paypal',
            'privacy_accepted' => $privacyRule,
        ], [
            'privacy_accepted.required' => 'Bitte stimmen Sie der Datenschutzerklärung zu.',
            'privacy_accepted.accepted' => 'Bitte stimmen Sie der Datenschutzerklärung zu.',
            'customer_organization.required' => 'Bitte geben Sie Ihre Organisation/Einrichtung an.',
        ]);

        // Validate PayPal selection
        if ($request->payment_method === 'paypal') {
            if ($event->organization?->hasExternalInvoicing()) {
                return back()->withInput()
                    ->with('error', 'PayPal ist bei externer Rechnungsstellung nicht verfügbar.');
            }
            if (! $event->organization?->hasPayPalConfigured()) {
                return back()->withInput()
                    ->with('error', 'PayPal ist für diesen Veranstalter nicht verfügbar.');
            }
        }

        try {
            $result = DB::transaction(function () use ($request, $event) {
                $subtotal = 0;
                $ticketData = [];

                // Validiere und berechne Tickets
                foreach ($request->tickets as $index => $ticketInput) {
                    // Überspringe wenn ticketInput null ist
                    if ($ticketInput === null || ! is_array($ticketInput)) {
                        Log::warning('Skipping invalid ticket input', ['index' => $index, 'value' => $ticketInput]);

                        continue;
                    }

                    // Überspringe wenn quantity nicht gesetzt ist oder 0 ist
                    if (! isset($ticketInput['quantity']) || $ticketInput['quantity'] < 1) {
                        Log::debug('Skipping ticket with zero quantity', ['index' => $index, 'ticket' => $ticketInput]);

                        continue;
                    }

                    // Überspringe wenn ticket_type_id nicht gesetzt ist oder null ist
                    if (! isset($ticketInput['ticket_type_id']) || $ticketInput['ticket_type_id'] === null) {
                        Log::warning('Skipping ticket with null ticket_type_id', ['index' => $index, 'ticket' => $ticketInput]);

                        continue;
                    }

                    try {
                        // Sperre verhindert Überbuchung bei gleichzeitigen Buchungen
                        $ticketType = TicketType::whereKey($ticketInput['ticket_type_id'])
                            ->where('event_id', $event->id)
                            ->lockForUpdate()
                            ->firstOrFail();
                    } catch (\Exception $e) {
                        Log::error('Ticket type not found', [
                            'ticket_type_id' => $ticketInput['ticket_type_id'],
                            'error' => $e->getMessage(),
                        ]);
                        throw new \Exception('Ungültige Ticketart ausgewählt.');
                    }

                    // Prüfe ob Ticket aktiv und im Verkaufszeitraum ist
                    if (! $ticketType->isOnSale()) {
                        throw new \Exception("Das Ticket \"{$ticketType->name}\" ist nicht verfügbar oder außerhalb des Verkaufszeitraums.");
                    }

                    // Prüfe Verfügbarkeit
                    if ($ticketType->availableQuantity() < $ticketInput['quantity']) {
                        throw new \Exception("Nicht genügend Tickets für {$ticketType->name} verfügbar.");
                    }

                    // Prüfe Min/Max
                    if ($ticketInput['quantity'] < $ticketType->min_per_order) {
                        throw new \Exception("Mindestbestellmenge für {$ticketType->name}: {$ticketType->min_per_order}");
                    }

                    if ($ticketType->max_per_order && $ticketInput['quantity'] > $ticketType->max_per_order) {
                        throw new \Exception("Maximalbestellmenge für {$ticketType->name}: {$ticketType->max_per_order}");
                    }

                    $itemTotal = $ticketType->price * $ticketInput['quantity'];
                    $subtotal += $itemTotal;

                    $ticketData[] = [
                        'ticket_type' => $ticketType,
                        'quantity' => $ticketInput['quantity'],
                        'price' => $ticketType->price,
                    ];
                }

                // Prüfe ob mindestens ein Ticket ausgewählt wurde
                if (empty($ticketData)) {
                    throw new \Exception('Bitte wählen Sie mindestens ein Ticket aus.');
                }

                // Prüfe die Gesamtanzahl gegen max_attendees der Veranstaltung
                $totalQuantity = array_sum(array_column($ticketData, 'quantity'));
                if ($event->max_attendees) {
                    $availableSlots = $event->availableTickets();
                    if ($totalQuantity > $availableSlots) {
                        throw new \Exception("Nicht genügend Plätze verfügbar. Noch {$availableSlots} von {$event->max_attendees} Plätzen frei.");
                    }
                }

                // Rabattcode prüfen
                $discount = 0;
                $discountCodeId = null;

                if ($request->discount_code) {
                    $discountCode = DiscountCode::where('code', $request->discount_code)
                        ->where(function ($q) use ($event) {
                            $q->whereNull('event_id')
                                ->orWhere('event_id', $event->id);
                        })
                        ->first();

                    if ($discountCode && $discountCode->isValid()) {
                        $discount = $discountCode->calculateDiscount($subtotal);
                        $discountCodeId = $discountCode->id;
                        $discountCode->increment('usage_count');
                    }
                }

                $total = $subtotal - $discount;

                // Generiere E-Mail-Verifizierungs-Token für Gäste (ohne Account)
                $emailVerificationToken = null;
                if (! auth()->check()) {
                    $emailVerificationToken = \Illuminate\Support\Str::random(60);
                }

                // Bei kostenlosen Tickets direkt bestätigen oder auf manuelle Freigabe warten
                $isFree = $total == 0;

                if ($isFree) {
                    if ($event->free_ticket_auto_confirm) {
                        // Automatische Bestätigung (bisheriges Verhalten)
                        $initialStatus = 'confirmed';
                        $initialPaymentStatus = 'paid';
                        $confirmedAt = now();
                    } else {
                        // Manuelle Bestätigung erforderlich
                        $initialStatus = 'pending_approval';
                        $initialPaymentStatus = 'paid'; // Kostenlos = keine Zahlung nötig
                        $confirmedAt = null;
                    }
                } elseif ($event->releasesTicketsBeforeInvoice() && $request->payment_method !== 'paypal') {
                    // Externe Fakturierung mit Ticketversand vor Rechnungsstellung:
                    // Buchung sofort bestätigen, Rechnung stellt der Veranstalter später (ggf. nach der Veranstaltung)
                    $initialStatus = 'confirmed';
                    $initialPaymentStatus = 'pending';
                    $confirmedAt = now();
                } else {
                    $initialStatus = 'pending';
                    $initialPaymentStatus = 'pending';
                    $confirmedAt = null;
                }

                // Erstelle Buchung
                $booking = Booking::create([
                    'event_id' => $event->id,
                    'user_id' => auth()->id(),
                    'customer_name' => $request->customer_name,
                    'customer_email' => $request->customer_email,
                    'customer_phone' => $request->customer_phone,
                    'customer_organization' => $request->customer_organization,
                    'billing_company' => $request->billing_company,
                    'billing_vat_id' => $request->billing_vat_id,
                    'billing_address' => $request->billing_address,
                    'billing_postal_code' => $request->billing_postal_code,
                    'billing_city' => $request->billing_city,
                    'billing_country' => $request->billing_country,
                    'email_verification_token' => $emailVerificationToken,
                    'subtotal' => $subtotal,
                    'discount' => $discount,
                    'total' => $total,
                    'status' => $initialStatus,
                    'payment_status' => $initialPaymentStatus,
                    'payment_method' => ($event->organization?->hasExternalInvoicing())
                        ? 'invoice'
                        : ($request->payment_method ?? 'invoice'),
                    'confirmed_at' => $confirmedAt,
                    'discount_code_id' => $discountCodeId,
                    'additional_data' => $request->except(['_token', 'tickets', 'customer_name', 'customer_email', 'customer_phone', 'billing_company', 'billing_vat_id', 'billing_address', 'billing_postal_code', 'billing_city', 'billing_country', 'discount_code', 'payment_method']),
                ]);

                // Erstelle Buchungspositionen
                foreach ($ticketData as $data) {
                    for ($i = 0; $i < $data['quantity']; $i++) {
                        BookingItem::create([
                            'booking_id' => $booking->id,
                            'ticket_type_id' => $data['ticket_type']->id,
                            'price' => $data['price'],
                            'quantity' => 1,
                            // Bei nur einem Ticket automatisch den Käufer als Teilnehmer eintragen
                            'attendee_name' => $totalQuantity === 1 ? $request->customer_name : null,
                            'attendee_email' => $totalQuantity === 1 ? $request->customer_email : null,
                            'attendee_organization' => $totalQuantity === 1 ? $request->customer_organization : null,
                        ]);
                    }

                    // Aktualisiere verkaufte Menge
                    $data['ticket_type']->increment('quantity_sold', $data['quantity']);
                }

                // Wenn nur ein Ticket, markiere als personalisiert
                if ($totalQuantity === 1) {
                    $booking->update([
                        'tickets_personalized' => true,
                        'tickets_personalized_at' => now(),
                    ]);
                }

                // Lade Beziehungen für E-Mail-Versand
                $booking->load([
                    'items.ticketType',
                    'event.organization.users',
                    'event.category',
                ]);

                // PayPal-Zahlung: Weiterleitung zu PayPal (E-Mails erst nach erfolgreicher Zahlung)
                if (! $isFree && $request->payment_method === 'paypal') {
                    return ['paypal', $booking];
                }

                return ['created', $booking];
            });
        } catch (\Exception $e) {
            Log::error('Booking store error', [
                'event_id' => $event->id,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'request_data' => $request->except(['_token']),
            ]);

            return back()->withInput()
                ->with('error', 'Fehler beim Erstellen der Buchung: '.$e->getMessage());
        }

        [$outcome, $booking] = $result;

        // Wer gerade gebucht hat, darf die Buchung in dieser Sitzung ohne erneute Verifizierung sehen
        session()->put('booking_access_'.$booking->id, true);

        if ($outcome === 'paypal') {
            $waitlistClaim?->markAsConverted();
            $approvalUrl = $this->startPayPalCheckout($booking);
            if ($approvalUrl) {
                return redirect()->away($approvalUrl);
            }

            return redirect()->route('bookings.show', $booking->booking_number)
                ->with('warning', 'Die Verbindung zu PayPal konnte nicht hergestellt werden. Ihre Plätze sind reserviert – '
                    .'bitte versuchen Sie die Zahlung erneut oder wählen Sie die Zahlung per Rechnung.');
        }

        // Genau eine E-Mail an den Kunden – abhängig vom Buchungsweg (nach dem Speichern, damit ein
        // Mailfehler die Buchung nicht verhindert)
        try {
            if ($booking->status === 'pending_approval') {
                // Eingangsbestätigung ohne Zugangsdaten
                Mail::to($booking->customer_email)->send(new \App\Mail\BookingPendingApproval($booking));
            } else {
                // Kostenfrei: Bestätigung inkl. Tickets/Zugangsdaten; kostenpflichtig: Bestätigung mit Rechnung & Zahlungsinfos
                Mail::to($booking->customer_email)->send(new \App\Mail\BookingConfirmation($booking));
            }
        } catch (\Throwable $e) {
            Log::error('Buchungsbestätigung konnte nicht versendet werden', [
                'booking_number' => $booking->booking_number,
                'error' => $e->getMessage(),
            ]);
        }

        if ($booking->status === 'pending_approval') {
            $successMessage = 'Ihre Anmeldung ist eingegangen und wartet auf die Bestätigung durch den Veranstalter. Sie erhalten eine E-Mail, sobald sie bestätigt ist.';
        } elseif ($booking->isFree()) {
            $successMessage = 'Ihre Anmeldung ist bestätigt! Die Bestätigung mit allen Details haben wir Ihnen per E-Mail geschickt.';
        } elseif ($booking->ticketsReleasedBeforePayment()) {
            $successMessage = 'Ihre Buchung ist bestätigt! Tickets bzw. Zugangsdaten haben wir Ihnen per E-Mail geschickt. Die Rechnung erhalten Sie separat vom Veranstalter.';
        } elseif ($event->organization?->hasExternalInvoicing()) {
            $successMessage = 'Buchung erfolgreich! Sie erhalten eine Buchungsbestätigung per E-Mail. Die Rechnung stellt Ihnen der Veranstalter separat zu.';
        } else {
            $successMessage = 'Buchung erfolgreich! Die Rechnung mit den Zahlungsinformationen haben wir Ihnen per E-Mail geschickt.';
        }

        // Veranstalter informieren
        app(BookingWorkflowService::class)->notifyOrganizers(
            $booking,
            $booking->status === 'pending_approval'
                ? new \App\Notifications\BookingApprovalRequiredNotification($booking)
                : new \App\Notifications\NewBookingNotification($booking)
        );

        $waitlistClaim ? $waitlistClaim->markAsConverted() : $this->markWaitlistConverted($booking);

        return redirect()->route('bookings.show', $booking->booking_number)
            ->with('success', $successMessage);
    }

    /**
     * Markiert einen Wartelisten-Eintrag als umgewandelt, wenn der Kunde über die Warteliste kam.
     */
    protected function markWaitlistConverted(Booking $booking): void
    {
        $waitlistEntry = \App\Models\EventWaitlist::where('event_id', $booking->event_id)
            ->where('email', $booking->customer_email)
            ->where('status', 'notified')
            ->first();

        $waitlistEntry?->markAsConverted();
    }

    /**
     * PayPal-Instanz für die veranstaltende Organisation (im Test über den Container austauschbar).
     */
    protected function paypalFor(?\App\Models\Organization $organization): PayPalService
    {
        return app()->bound(PayPalService::class)
            ? app(PayPalService::class)
            : new PayPalService($organization);
    }

    /**
     * Legt eine PayPal-Bestellung an und liefert die Freigabe-URL (oder null bei Fehlern).
     */
    protected function startPayPalCheckout(Booking $booking): ?string
    {
        try {
            $booking->loadMissing(['event.organization', 'items.ticketType']);
            $paypalService = $this->paypalFor($booking->event->organization);

            if (! $paypalService->isAvailable()) {
                throw new \Exception('PayPal ist für diesen Veranstalter nicht konfiguriert.');
            }

            $paypalOrder = $paypalService->createOrder($booking);
            $approvalUrl = collect($paypalOrder['links'] ?? [])->firstWhere('rel', 'approve')['href'] ?? null;

            if (! $paypalOrder || ! isset($paypalOrder['id']) || ! $approvalUrl) {
                throw new \Exception('PayPal-Bestellung konnte nicht erstellt werden.');
            }

            $booking->update([
                'additional_data' => array_merge($booking->additional_data ?? [], [
                    'paypal_order_id' => $paypalOrder['id'],
                ]),
            ]);

            return $approvalUrl;
        } catch (\Throwable $e) {
            Log::error('PayPal-Checkout konnte nicht gestartet werden', [
                'booking_number' => $booking->booking_number,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Abgebrochene PayPal-Zahlung erneut starten.
     */
    public function retryPayment($bookingNumber)
    {
        $booking = Booking::where('booking_number', $bookingNumber)
            ->with(['event.organization', 'items.ticketType'])
            ->firstOrFail();

        if (! $this->hasBookingAccess($booking)) {
            abort(403, 'Nicht berechtigt.');
        }

        if (! $booking->canRetryOnlinePayment()) {
            return redirect()->route('bookings.show', $bookingNumber)
                ->with('error', 'Für diese Buchung ist keine Online-Zahlung (mehr) möglich.');
        }

        $approvalUrl = $this->startPayPalCheckout($booking);
        if ($approvalUrl) {
            return redirect()->away($approvalUrl);
        }

        return redirect()->route('bookings.show', $bookingNumber)
            ->with('error', 'Die Verbindung zu PayPal ist fehlgeschlagen. Bitte versuchen Sie es später erneut oder wählen Sie die Zahlung per Rechnung.');
    }

    /**
     * Feedback zur Veranstaltung – auch für Gastbuchungen ohne Benutzerkonto (über den persönlichen Buchungslink).
     */
    public function storeFeedback(Request $request, $bookingNumber)
    {
        $booking = Booking::where('booking_number', $bookingNumber)
            ->with(['event', 'review'])
            ->firstOrFail();

        if (! $this->hasBookingAccess($booking)) {
            abort(403, 'Nicht berechtigt.');
        }

        if (! $booking->isReadyForParticipation() || ! $booking->event->end_date?->isPast()) {
            return back()->with('error', 'Feedback ist nach der Veranstaltung möglich.');
        }

        if (! $booking->event->reviews_enabled) {
            return back()->with('info', 'Für diese Veranstaltung werden keine Bewertungen erbeten.');
        }

        $alreadyReviewed = $booking->review
            || ($booking->user_id && $booking->event->reviews()->where('user_id', $booking->user_id)->exists());
        if ($alreadyReviewed) {
            return back()->with('info', 'Vielen Dank – Sie haben bereits ein Feedback abgegeben.');
        }

        $validated = $request->validate([
            'rating' => 'required|integer|min:1|max:5',
            'comment' => 'nullable|string|max:1000',
        ], [
            'rating.required' => 'Bitte bewerten Sie die Veranstaltung mit 1 bis 5 Sternen.',
        ]);

        $review = \App\Models\EventReview::create([
            'event_id' => $booking->event_id,
            'booking_id' => $booking->id,
            'user_id' => $booking->user_id,
            'rating' => $validated['rating'],
            'comment' => $validated['comment'] ?? null,
            'is_approved' => false,
        ]);

        app(BookingWorkflowService::class)->notifyOrganizers($booking, new \App\Notifications\NewReviewNotification($review));

        return redirect()->to(route('bookings.show', $bookingNumber).'#feedback')
            ->with('success', 'Vielen Dank für Ihre Bewertung! Sie wird nach kurzer Prüfung veröffentlicht.');
    }

    /**
     * Von PayPal auf Zahlung per Rechnung wechseln.
     */
    public function switchToInvoice($bookingNumber)
    {
        $booking = Booking::where('booking_number', $bookingNumber)
            ->with(['event.organization', 'items.ticketType'])
            ->firstOrFail();

        if (! $this->hasBookingAccess($booking)) {
            abort(403, 'Nicht berechtigt.');
        }

        if (! $booking->canRetryOnlinePayment()) {
            return redirect()->route('bookings.show', $bookingNumber)
                ->with('error', 'Die Zahlungsart dieser Buchung kann nicht mehr geändert werden.');
        }

        $booking->update(['payment_method' => 'invoice']);
        $booking->refresh()->load(['event.organization', 'items.ticketType']);

        try {
            Mail::to($booking->customer_email)->send(new \App\Mail\BookingConfirmation($booking));
        } catch (\Throwable $e) {
            Log::error('Rechnungsmail nach Zahlartwechsel fehlgeschlagen', [
                'booking_number' => $bookingNumber,
                'error' => $e->getMessage(),
            ]);
        }

        app(BookingWorkflowService::class)->notifyOrganizers($booking, new \App\Notifications\NewBookingNotification($booking));

        return redirect()->route('bookings.show', $bookingNumber)
            ->with('success', 'Zahlungsart geändert. Die Rechnung mit den Zahlungsinformationen haben wir Ihnen per E-Mail geschickt.');
    }

    public function show($bookingNumber)
    {
        // Eingeloggte User: direkt nach user_id suchen (kein Enumeration-Leak)
        if (auth()->check()) {
            $booking = Booking::where('booking_number', $bookingNumber)
                ->with(['event.organization', 'items.ticketType'])
                ->firstOrFail();

            // Eingeloggte User sehen ihre eigenen Buchungen
            if (auth()->id() === $booking->user_id) {
                return view('bookings.show', compact('booking'));
            }

            // Eingeloggte User mit Session-Zugriff (z. B. nach Gast-Verifizierung)
            if (session()->has('booking_access_'.$booking->id)) {
                return view('bookings.show', compact('booking'));
            }

            // Administration und Veranstalter-Team der Organisation (nur lesend, gleiche Regel
            // wie in der Buchungsverwaltung); Aktionen bleiben dem Buchenden vorbehalten.
            if (auth()->user()->can('view', $booking)) {
                return view('bookings.show', compact('booking'));
            }

            // Kein Zugriff: 404 statt Redirect (verhindert Enumeration)
            abort(404);
        }

        // Gäste: Buchung laden und Session-Zugriff prüfen
        $booking = Booking::where('booking_number', $bookingNumber)
            ->with(['event.organization', 'items.ticketType'])
            ->firstOrFail();

        if (session()->has('booking_access_'.$booking->id)) {
            return view('bookings.show', compact('booking'));
        }

        // Gast ohne Session-Zugriff: zur Verifikationsseite leiten
        // (Existenz der Buchungsnummer ist hier unkritisch, da kein Inhalt preisgegeben wird)
        return redirect()->route('bookings.verify', $bookingNumber)
            ->with('info', 'Bitte verifizieren Sie Ihre E-Mail-Adresse, um auf die Buchungsdetails zuzugreifen.');
    }

    public function verify($bookingNumber)
    {
        $booking = Booking::where('booking_number', $bookingNumber)->firstOrFail();

        return view('bookings.verify', compact('booking'));
    }

    public function verifyEmail(Request $request, $bookingNumber)
    {
        $request->validate([
            'email' => 'required|email',
        ]);

        $booking = Booking::where('booking_number', $bookingNumber)->firstOrFail();

        // Timing-sicherer Vergleich, um Timing-Angriffe zu vermeiden
        if (hash_equals($booking->customer_email, $request->email)) {
            session()->put('booking_access_'.$booking->id, true);

            return redirect()->route('bookings.show', $bookingNumber);
        }

        // Generische Fehlermeldung: verrät nicht, ob die Buchungsnummer existiert
        // oder ob nur die E-Mail falsch ist (verhindert Enumeration)
        return back()->withErrors([
            'email' => 'Die eingegebenen Daten konnten nicht verifiziert werden.',
        ]);
    }

    public function cancel(Request $request, $bookingNumber)
    {
        $booking = Booking::where('booking_number', $bookingNumber)
            ->with(['event.organization', 'items.ticketType'])
            ->firstOrFail();

        // Nur der Bucher (Konto oder verifizierte Sitzung) darf stornieren –
        // die Buchungsnummer allein reicht nicht aus.
        if (! $this->hasBookingAccess($booking)) {
            abort(403, 'Sie sind nicht berechtigt, diese Buchung zu stornieren.');
        }

        if (! $booking->isActive() || $booking->status === 'completed') {
            return back()->with('error', 'Diese Buchung kann nicht mehr storniert werden.');
        }

        // Prüfe ob Stornierung gemäß Veranstaltungsrichtlinie erlaubt ist
        if (! $booking->event->canCancelBooking()) {
            if (! $booking->event->cancellation_allowed) {
                return back()->with('error', 'Eine Stornierung durch den Teilnehmer ist für diese Veranstaltung nicht möglich.');
            }

            return back()->with('error', 'Die Stornierungsfrist ist abgelaufen. Eine Stornierung war bis '.$booking->event->cancellation_days_before.' Tag(e) vor Veranstaltungsbeginn möglich.');
        }

        // Storno inkl. Kontingent-Freigabe, Stornobestätigung und Veranstalter-Info.
        // Die Warteliste wird zentral im BookingObserver benachrichtigt.
        app(BookingWorkflowService::class)->cancel($booking, 'customer');

        return back()->with('success', 'Buchung erfolgreich storniert. Eine Bestätigung wurde per E-Mail versendet.');
    }

    public function validateDiscountCode(Request $request)
    {
        $request->validate([
            'code' => 'required|string',
            'event_id' => 'required|exists:events,id',
            'subtotal' => 'required|numeric|min:0',
        ]);

        $discountCode = DiscountCode::where('code', $request->code)
            ->where(function ($q) use ($request) {
                $q->whereNull('event_id')
                    ->orWhere('event_id', $request->event_id);
            })
            ->first();

        if (! $discountCode) {
            return response()->json([
                'valid' => false,
                'message' => 'Ungültiger Rabattcode',
            ], 404);
        }

        if (! $discountCode->isValid()) {
            return response()->json([
                'valid' => false,
                'message' => 'Dieser Rabattcode ist nicht mehr gültig.',
            ], 400);
        }

        $discount = $discountCode->calculateDiscount($request->subtotal);

        return response()->json([
            'valid' => true,
            'discount' => $discount,
            'discount_formatted' => number_format($discount, 2, ',', '.').' €',
            'type' => $discountCode->discount_type,
            'value' => $discountCode->discount_value,
        ]);
    }

    public function downloadInvoice($bookingNumber)
    {
        $booking = Booking::withTrashed()
            ->where('booking_number', $bookingNumber)
            ->with(['event.organization', 'items.ticketType'])
            ->firstOrFail();

        // Kein Download bei externer Rechnungsstellung
        if ($booking->event->organization?->hasExternalInvoicing()) {
            abort(403, 'Rechnungen werden bei diesem Veranstalter extern erstellt.');
        }

        $this->authorize('download', $booking);

        $pdfService = app(TicketPdfService::class);

        return $pdfService->downloadInvoice($booking);
    }

    public function downloadTicket($bookingNumber)
    {
        $booking = Booking::withTrashed()
            ->where('booking_number', $bookingNumber)
            ->with(['event.organization', 'items.ticketType'])
            ->firstOrFail();

        $this->authorize('download', $booking);

        // Tickets gibt es erst, wenn die Buchung bestätigt UND bezahlt ist (kostenfrei/extern zählt als bezahlt) –
        // dieselbe Regel wie beim E-Mail-Versand. Veranstalter dürfen bestätigte Buchungen auch vor Zahlungseingang laden.
        $isOrganizer = auth()->check() && app(\App\Policies\BookingPolicy::class)->update(auth()->user(), $booking);
        $allowed = $isOrganizer
            ? in_array($booking->status, ['confirmed', 'completed'])
            : $booking->isReadyForParticipation();

        if (! $allowed) {
            abort(403, 'Tickets stehen zur Verfügung, sobald Ihre Buchung bestätigt und bezahlt ist.');
        }

        $pdfService = app(TicketPdfService::class);

        // Verwende individuelle Tickets für alle Buchungen
        $filename = "Tickets_{$booking->booking_number}.pdf";

        return response($pdfService->getAllIndividualTicketsContent($booking), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    public function downloadCertificate($bookingNumber)
    {
        $booking = Booking::withTrashed()
            ->where('booking_number', $bookingNumber)
            ->with(['event.organization', 'items.ticketType'])
            ->firstOrFail();

        $this->authorize('download', $booking);

        $certificateService = app(\App\Services\CertificateService::class);

        // Check if certificate can be generated
        if (! $certificateService->canGenerateCertificate($booking)) {
            return back()->with('error', 'Zertifikat kann nur für bestätigte und abgeschlossene Veranstaltungen heruntergeladen werden.');
        }

        return $certificateService->downloadCertificate($booking);
    }

    /**
     * Download individual certificate for a specific attendee
     */
    public function downloadIndividualCertificate($bookingNumber, $itemId)
    {
        $booking = Booking::withTrashed()
            ->where('booking_number', $bookingNumber)
            ->with(['event.organization', 'items.ticketType'])
            ->firstOrFail();

        $this->authorize('download', $booking);

        // Finde das BookingItem
        $item = $booking->items()->findOrFail($itemId);

        $certificateService = app(\App\Services\CertificateService::class);

        // Check if certificate can be generated for this item
        if (! $certificateService->canGenerateIndividualCertificate($item)) {
            return back()->with('error', 'Zertifikat kann nur für eingecheckte Teilnehmer nach Ende der Veranstaltung heruntergeladen werden.');
        }

        return $certificateService->downloadIndividualCertificate($item);
    }

    /**
     * Download iCal file for booking
     */
    public function downloadIcal($bookingNumber)
    {
        $booking = Booking::withTrashed()
            ->where('booking_number', $bookingNumber)
            ->with(['event.organization'])
            ->firstOrFail();

        $this->authorize('download', $booking);

        $calendarService = app(\App\Services\CalendarService::class);

        return $calendarService->downloadBookingIcal($booking);
    }

    /**
     * Verify email address for guest booking via token (from email link)
     */
    public function verifyEmailToken($bookingNumber, $token)
    {
        $booking = Booking::where('booking_number', $bookingNumber)
            ->where('email_verification_token', $token)
            ->firstOrFail();

        // Der Link bleibt als persönlicher Zugang zur Buchung gültig (wird in allen Buchungs-E-Mails verwendet)
        session()->put('booking_access_'.$booking->id, true);

        if ($booking->email_verified_at) {
            return redirect()->route('bookings.show', $booking->booking_number);
        }

        $booking->update(['email_verified_at' => now()]);

        return redirect()->route('bookings.show', $booking->booking_number)
            ->with('success', 'E-Mail-Adresse bestätigt. Über den Link in Ihren E-Mails gelangen Sie jederzeit direkt zu Ihrer Buchung.');
    }

    /**
     * Show personalization form for tickets
     */
    public function personalizeTickets($bookingNumber)
    {
        $booking = Booking::where('booking_number', $bookingNumber)
            ->with(['event', 'items.ticketType'])
            ->firstOrFail();

        // Check access
        if (! $this->hasBookingAccess($booking)) {
            return redirect()->route('bookings.verify', $bookingNumber)
                ->with('error', 'Bitte verifizieren Sie Ihre E-Mail-Adresse.');
        }

        // Personalisierung ist ab Buchung bis Veranstaltungsbeginn möglich (auch nachträgliche Korrekturen)
        if (! $booking->canBePersonalized()) {
            return redirect()->route('bookings.show', $bookingNumber)
                ->with('info', 'Für diese Buchung ist keine Personalisierung (mehr) möglich.');
        }

        return view('bookings.personalize', compact('booking'));
    }

    /**
     * Save personalized ticket information
     */
    public function savePersonalization(Request $request, $bookingNumber)
    {
        $booking = Booking::where('booking_number', $bookingNumber)
            ->with(['event', 'items'])
            ->firstOrFail();

        // Check access
        if (! $this->hasBookingAccess($booking)) {
            abort(403, 'Nicht berechtigt.');
        }

        if (! $booking->canBePersonalized()) {
            return redirect()->route('bookings.show', $bookingNumber)
                ->with('error', 'Für diese Buchung ist keine Personalisierung (mehr) möglich.');
        }

        // Validate
        $orgRule = $booking->event->requiresOrganizationField()
            ? 'required|string|max:255'
            : 'nullable|string|max:255';

        $request->validate([
            'attendees' => 'required|array',
            'attendees.*.attendee_name' => 'required|string|max:255',
            'attendees.*.attendee_email' => 'required|email|max:255',
            'attendees.*.attendee_organization' => $orgRule,
        ], [
            'attendees.*.attendee_name.required' => 'Name ist erforderlich.',
            'attendees.*.attendee_email.required' => 'E-Mail ist erforderlich.',
            'attendees.*.attendee_email.email' => 'Bitte eine gültige E-Mail-Adresse eingeben.',
            'attendees.*.attendee_organization.required' => 'Organisation/Einrichtung ist erforderlich.',
        ]);

        try {
            DB::transaction(function () use ($request, $booking) {
                foreach ($request->attendees as $itemId => $attendeeData) {
                    $item = $booking->items()->find($itemId);
                    if ($item) {
                        $item->update([
                            'attendee_name' => $attendeeData['attendee_name'],
                            'attendee_email' => $attendeeData['attendee_email'],
                            'attendee_organization' => $attendeeData['attendee_organization'] ?? null,
                        ]);
                    }
                }

                // Mark booking as personalized
                $booking->update([
                    'tickets_personalized' => true,
                    'tickets_personalized_at' => now(),
                ]);
            });

            $booking->refresh()->load(['event.organization', 'items.ticketType']);

            // Ist die Buchung bereits bestätigt und bezahlt, gehen die (personalisierten) Tickets
            // bzw. Zugangsdaten sofort raus – sonst automatisch nach Zahlungseingang.
            if ($booking->isReadyForParticipation()) {
                // Bucher erhält alle Tickets, eingetragene Personen mit eigener Adresse ihr eigenes
                app(BookingWorkflowService::class)->deliverTickets($booking);

                $message = ($booking->hasTicketDocument()
                    ? 'Teilnehmende gespeichert! Die personalisierten Tickets wurden per E-Mail versendet.'
                    : 'Teilnehmende gespeichert! Die Bestätigung mit allen Details wurde per E-Mail versendet.')
                    .' Eingetragene Personen mit eigener E-Mail-Adresse erhalten ihr Ticket bzw. ihre Zugangsdaten direkt.';
            } else {
                $message = 'Teilnehmende gespeichert! Tickets bzw. Zugangsdaten erhalten Sie automatisch, sobald Ihre Buchung bestätigt und bezahlt ist.';
            }

            return redirect()->route('bookings.show', $bookingNumber)
                ->with('success', $message);
        } catch (\Exception $e) {
            Log::error('Fehler bei Ticket-Personalisierung', [
                'booking_number' => $bookingNumber,
                'error' => $e->getMessage(),
            ]);

            return back()->withInput()
                ->with('error', 'Fehler beim Speichern: '.$e->getMessage());
        }
    }

    /**
     * Check if user has access to booking
     */
    protected function hasBookingAccess(Booking $booking): bool
    {
        // Logged in user with matching user_id
        if (auth()->check() && auth()->id() === $booking->user_id) {
            return true;
        }

        // Guest with session access (after email verification)
        if (session()->has('booking_access_'.$booking->id)) {
            return true;
        }

        return false;
    }

    /**
     * Show create account form for guest booking
     */
    public function createAccount($bookingNumber)
    {
        $booking = Booking::where('booking_number', $bookingNumber)
            ->whereNull('user_id')
            ->firstOrFail();

        // Check access
        if (! session()->has('booking_access_'.$booking->id)) {
            return redirect()->route('bookings.verify', $bookingNumber)
                ->with('error', 'Bitte verifizieren Sie Ihre E-Mail-Adresse.');
        }

        // Check if user with this email already exists
        $existingUser = User::where('email', $booking->customer_email)->first();

        return view('bookings.create-account', compact('booking', 'existingUser'));
    }

    /**
     * Store newly created account and link to booking
     */
    public function storeAccount(Request $request, $bookingNumber)
    {
        $booking = Booking::where('booking_number', $bookingNumber)
            ->whereNull('user_id')
            ->firstOrFail();

        // Check access
        if (! session()->has('booking_access_'.$booking->id)) {
            return redirect()->route('bookings.verify', $bookingNumber)
                ->with('error', 'Bitte verifizieren Sie Ihre E-Mail-Adresse.');
        }

        $request->validate([
            'password' => 'required|string|min:8|confirmed',
            'terms' => 'required|accepted',
        ]);

        try {
            DB::beginTransaction();

            // Create new user account
            $user = User::create([
                'name' => $booking->customer_name,
                'email' => $booking->customer_email,
                'password' => bcrypt($request->password),
                'email_verified_at' => now(), // Already verified via booking
                'phone' => $booking->customer_phone,
            ]);

            // Link booking to user
            $booking->update(['user_id' => $user->id]);

            // Find all other bookings with the same email and link them
            Booking::where('customer_email', $booking->customer_email)
                ->whereNull('user_id')
                ->update(['user_id' => $user->id]);

            DB::commit();

            // Log the user in
            auth()->login($user);

            // Clear session access
            session()->forget('booking_access_'.$booking->id);

            return redirect()->route('bookings.show', $bookingNumber)
                ->with('success', 'Ihr Benutzerkonto wurde erfolgreich erstellt und mit Ihrer Buchung verknüpft!');

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error creating account from booking', [
                'booking_number' => $bookingNumber,
                'error' => $e->getMessage(),
            ]);

            return back()->withInput()
                ->with('error', 'Fehler beim Erstellen des Kontos: '.$e->getMessage());
        }
    }

    /**
     * Link booking to existing account
     */
    public function linkAccount(Request $request, $bookingNumber)
    {
        $booking = Booking::where('booking_number', $bookingNumber)
            ->whereNull('user_id')
            ->firstOrFail();

        // Check access
        if (! session()->has('booking_access_'.$booking->id)) {
            return redirect()->route('bookings.verify', $bookingNumber)
                ->with('error', 'Bitte verifizieren Sie Ihre E-Mail-Adresse.');
        }

        $request->validate([
            'password' => 'required|string',
        ]);

        // Find user by email
        $user = User::where('email', $booking->customer_email)->first();

        if (! $user) {
            return back()->withErrors(['password' => 'Kein Konto mit dieser E-Mail-Adresse gefunden.']);
        }

        // Verify password
        if (! Hash::check($request->password, $user->password)) {
            return back()->withErrors(['password' => 'Falsches Passwort.']);
        }

        try {
            DB::beginTransaction();

            // Link booking to user
            $booking->update(['user_id' => $user->id]);

            // Find all other bookings with the same email and link them
            Booking::where('customer_email', $booking->customer_email)
                ->whereNull('user_id')
                ->update(['user_id' => $user->id]);

            DB::commit();

            // Log the user in if not already
            if (! auth()->check()) {
                auth()->login($user);
            }

            // Clear session access
            session()->forget('booking_access_'.$booking->id);

            return redirect()->route('bookings.show', $bookingNumber)
                ->with('success', 'Ihre Buchung wurde erfolgreich mit Ihrem Konto verknüpft!');

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error linking booking to account', [
                'booking_number' => $bookingNumber,
                'error' => $e->getMessage(),
            ]);

            return back()->with('error', 'Fehler beim Verknüpfen: '.$e->getMessage());
        }
    }
}
