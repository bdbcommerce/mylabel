<?php

namespace App\Services\Telegram;

use App\Enums\EDocumentStatus;
use App\Models\CompanyRegistration;
use App\Models\EDocument;
use App\Models\Offer;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PriceAgreement;
use App\Models\Task;
use App\Models\Tender;
use App\Models\User;
use App\Services\Documents\GoodsReceiptWorkflow;
use App\Services\Documents\InvoiceBilling;
use App\Services\Documents\PurchaseOrderWorkflow;
use App\Services\Documents\SupplierInvoiceQueues;
use App\Services\Investments\InvestmentQueues;
use App\Services\Kpi\KpiMonthClose;
use App\Services\Leads\LeadQuery;
use App\Services\OneC\ExchangeHealth;
use App\Services\ServiceTickets\PartsWanted;
use App\Services\ServiceTickets\ServiceQueues;
use App\Services\Tasks\TaskQueues;
use App\Services\Tenders\TenderQueues;

/**
 * Sidebar counts (telegram-intake mockup): Leads = new unassigned Telegram leads plus the user's own leads with unread
 * messages (LeadQuery::badgeCount), Telegram = conversations with messages this user hasn't read,
 * Registrations = registrations waiting for review, Offers = unassigned website requests (S4, admin/operator). One
 * cheap query each, only for sections the user can open.
 */
class NavBadges
{
    public function __construct(private UnreadMessages $unread) {}

    /**
     * @return array<string, int>
     */
    public function for(User $user): array
    {
        $badges = [];

        if ($user->can('leads.view')) {
            $badges['leads'] = app(LeadQuery::class)->badgeCount($user);
        }

        if ($user->can('telegram-conversations.view')) {
            $badges['telegram'] = $this->unread->conversationCount($user);
        }

        if ($user->can('registrations.view')) {
            $badges['registrations'] = CompanyRegistration::pending()->count();
        }

        // Unassigned website requests (S4): only the roles that see every offer (admin, operator) see them at all.
        if ($user->can('offers.view') && $user->hasAnyRole(config('crm.document_visibility.offers', []))) {
            $badges['offers'] = Offer::query()->unassignedWebsiteDraft()->count();
        }

        // Deliveries / orders waiting for an invoice (S11 Q2): only for those who create invoices (admin, finance).
        if ($user->can('client-invoices.manage')) {
            $badges['invoices'] = app(InvoiceBilling::class)->queueCount();
        }

        // Open credit approval requests (S11 Part C spec §2): finance's Orders badge (admin keeps its badges as they are).
        if ($user->hasRole('finance') && ! $user->hasRole('admin') && $user->can('orders.view')) {
            $badges['orders'] = Order::query()->creditApprovalAsked()->count();
        }

        // Payments queue (S11 spec §2): unallocated (while credit > 0), unknown payer or flagged, each once.
        if ($user->can('payments.manage')) {
            $badges['payments'] = Payment::query()->queue()->count();
            // Amber when an unknown payer or a negative credit waits (spec §2); read by the layout as "payments:warn".
            $badges['payments:warn'] = (int) Payment::query()->where(fn ($query) => $query->unknownPayer()->orWhere('review_flag', 'negative_credit'))->exists();
        }

        // E-documents no host was found for (S13b review §3): admin, finance link them by hand.
        if ($user->can('e-documents.view')) {
            $badges['e-documents'] = EDocument::query()->unmatched()->where('status', '!=', EDocumentStatus::Cancelled)->count();
        }

        // S16 Part B: the 1C exchange's open problems, admins only (red: failing / stuck / cron down / queue; amber: late).
        if ($user->can('integrations.view') && $user->can('admin-only')) {
            $health = app(ExchangeHealth::class)->badge();
            $badges['sync-1c'] = $health['count'];
            $badges['sync-1c:bad'] = (int) $health['bad'];
            $badges['sync-1c:warn'] = (int) (! $health['bad'] && $health['warn']);
        }

        // Price agreements waiting for activation (S8 Q6): only for those who activate them (admins).
        if ($user->can('price-agreements.activate')) {
            $badges['price-agreements'] = PriceAgreement::query()->waiting()->count();
        }

        // Purchase orders waiting for approval (S12 G14): only for those who approve them (admins). No sidebar item
        // shows it until the PO screens are built.
        if ($user->can('purchase-orders.approve')) {
            $badges['purchase-orders'] = PurchaseOrderWorkflow::pendingApprovalCount($user);
        }

        // Goods receipts waiting for approval (S12 addendum §1): for those who approve them (admins), not merged with
        // the PO badge.
        if ($user->can('goods-receipts.approve')) {
            $badges['goods-receipts'] = GoodsReceiptWorkflow::waitingCount($user);
            // Amber (spec §2): goods are in the warehouse that 1C doesn't know yet.
            $badges['goods-receipts:warn'] = (int) ($badges['goods-receipts'] > 0);
        }

        // S13 Part C spec §1: supplier invoices waiting for this purchase manager / finance / admin user (union, once).
        if ($user->can('supplier-invoices.view')) {
            $queue = SupplierInvoiceQueues::badgeFor($user);
            $badges['supplier-invoices'] = $queue['count'];
            $badges['supplier-invoices:warn'] = (int) $queue['warn'];
            $badges['supplier-invoices:parts'] = $queue['parts'];
        }

        // S12b spec §2: one badge for everything waiting for this admin / finance user.
        if ($user->can('investments.view')) {
            $queues = InvestmentQueues::for($user);
            $badges['investments'] = $queues['total'];
            $badges['investments:warn'] = (int) $queues['warn'];
            // The title + sr text list the parts (spec §2).
            $badges['investments:parts'] = __('investments_ui.subnav.parts', ['agreements' => $queues['agreements'], 'carry' => $queues['carry'], 'payouts' => $queues['payouts']]);
        }

        // S14 C2: service tickets / equipment waiting for this user; parts for service (purchase managers).
        if ($user->can('service-tickets.view') || $user->can('equipment.manage')) {
            $service = ServiceQueues::badgeFor($user);
            $badges['service-tickets'] = $service['tickets'];
            $badges['service-tickets:warn'] = (int) $service['tickets_warn'];
            $badges['equipment'] = $service['equipment'];
            $badges['equipment:warn'] = (int) ($service['equipment'] > 0);
        }

        if ($user->can('purchase-orders.manage')) {
            $badges['service-parts'] = app(PartsWanted::class)->uncoveredCount();
            $badges['service-parts:warn'] = (int) ($badges['service-parts'] > 0);
        }

        // S15 D3: tenders due within 3 days or overdue in the viewer's scope (+ manager inactive for admin); amber when
        // any is past its deadline. Tasks (T3): own due today or overdue (+ assignee inactive for admin); amber when overdue.
        if ($user->can('tenders.view')) {
            $tenders = TenderQueues::badge($user);
            $badges['tenders'] = $tenders['count'];
            $badges['tenders:warn'] = (int) $tenders['overdue'];

            // Review m11: an admin's badge has two parts; the tooltip and sr text name both.
            if ($user->hasRole('admin') && $tenders['count'] > 0) {
                $badges['tenders:parts'] = __('tenders_ui.badge_parts', [
                    'due' => TenderQueues::dueSoonOrOverdue(Tender::query()->visibleTo($user))->count(),
                    'inactive' => TenderQueues::managerInactive(Tender::query()->visibleTo($user))->count(),
                ]);
            }
        }

        if ($user->can('tasks.view')) {
            $tasks = TaskQueues::badge($user);
            $badges['tasks'] = $tasks['count'];
            $badges['tasks:warn'] = (int) $tasks['overdue'];

            if ($user->hasRole('admin') && $tasks['count'] > 0) {
                $badges['tasks:parts'] = __('tasks_ui.badge_parts', [
                    'due' => Task::query()->active()->where('assignee_id', $user->id)->where('due_at', '<=', now()->endOfDay())->count(),
                    'inactive' => TaskQueues::assigneeInactive(Task::query())->count(),
                ]);
            }
        }

        // S15a K2: ended KPI months waiting for a close (kpi.close only); amber once one is past working day 5.
        if ($user->can('kpi.close')) {
            $months = app(KpiMonthClose::class)->pending($user);
            $badges['kpi'] = $months['count'];
            $badges['kpi:warn'] = (int) $months['late'];
        }

        return array_filter($badges);
    }
}
