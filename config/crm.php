<?php

/*
|--------------------------------------------------------------------------
| CRM navigation & sections
|--------------------------------------------------------------------------
|
| Drives the /crm sidebar, the per-section routes and their access gates.
| Labels are translation keys under lang/{locale}/crm.php ("crm.nav.*",
| "crm.columns.*"). An "ability" of "admin-only" (none today) fails closed
| to admins for a section with no permission in RolePermissionSeeder yet.
| A "soon" section renders as a disabled sidebar item and gets no route.
|
*/

return [

    /*
    | Interface languages, in switcher order. Uzbek (Latin) is the default
    | (APP_LOCALE=uz). Each user's choice is stored in users.locale.
    */
    'locales' => ['uz', 'ru', 'en'],

    /*
    | The app's default language (APP_LOCALE). A fixed copy: config('app.locale') is overwritten by every
    | App::setLocale() (SetLocale, bot replies), so it holds the current language, not the default.
    */
    'default_locale' => env('APP_LOCALE', 'uz'),

    'locale_names' => ['uz' => 'Oʻzbekcha', 'ru' => 'Русский', 'en' => 'English'],

    /*
    | Carbon locale used for dates under each app locale. Carbon's own `uz`
    | is Cyrillic, so Uzbek dates use `uz_Latn` while translations stay `uz`.
    */
    'date_locales' => ['uz' => 'uz_Latn'],

    /*
    | Every participant is a `users` row; roles tell them apart. Staff roles
    | carry `crm.access`; participant roles never do. A user may not hold
    | roles from both lists at once (enforced in User::assignRole/syncRoles).
    */
    'staff_roles' => ['admin', 'sales-manager', 'operator', 'finance', 'delivery', 'technical-service', 'purchase-manager'],
    'participant_roles' => ['customer', 'supplier'],

    /*
    | Local-dev login bypass (see App\Http\Middleware\DevAutoLogin). Only
    | honoured when APP_ENV=local; ignored in every other environment.
    */
    'dev_autologin' => (bool) env('CRM_DEV_AUTOLOGIN', false),
    'dev_user_email' => env('CRM_DEV_USER', 'test@example.com'),

    /*
    | Which roles see every document of a type (user, 2026-10-17). Anyone else
    | holding the type's view permission (sales-manager) sees only their own:
    | manager_id = them OR created_by = them. Out-of-scope records are a 404.
    */
    'document_visibility' => [
        'offers' => ['admin', 'operator'],
        'orders' => ['admin', 'operator', 'finance'],
        // Leads (2026-10-23): everyone else with leads.view sees their own plus the unassigned ones.
        'leads' => ['admin'],
        // Client invoices (S11 review §7): these roles see every invoice; anyone else with client-invoices.view (sales
        // managers) sees the invoices of orders they can see (ClientInvoice::visibleTo()).
        'client_invoices' => ['admin', 'finance', 'operator', 'technical-service'],
        // Service tickets (S14 Q4): these roles see every ticket; anyone else with service-tickets.view (sales managers)
        // sees the tickets of their own clients (manager_id = them) or opened by them.
        'service-tickets' => ['admin', 'operator', 'technical-service', 'finance'],
        // Tenders (S15 Q2): admin sees all; a sales manager sees the tenders they manage or created.
        'tenders' => ['admin'],
        // Employee KPI (S15a U6): these roles read everyone's ledger rows, plans and scores; anyone else with kpi.view
        // reads only their own (no ranking).
        'kpi' => ['admin', 'finance'],
    ],

    /*
    | Employee KPI (S15a, user 2026-12-02 U4 / U8, addendum §10.1).
    |  - Score per KPI = fact ÷ plan, capped at cap_pct, 0 below threshold_pct; no plan = no score.
    |  - Total score only for score_roles; weights per role over the KPIs built so far (S1 55, S3 10; S2, S4, S5 come
    |    with Part C), scaled to 100 % over the KPIs that have a score that month.
    |  - Technical service: service revenue fact / plan / achievement only, no total until Part C2 (pm 2026-12-02).
    |  - start_month_setting: the Setting key holding the KPI start month (YYYY-MM, set at go-live); earlier bank
    |    dates make opening rows that count nowhere.
    */
    'kpi' => [
        'cap_pct' => 150,
        'threshold_pct' => 70,
        // A person with several of these roles is scored by the first one listed.
        'score_roles' => ['sales-manager', 'technical-service', 'operator', 'finance', 'delivery', 'purchase-manager'],
        // Addendum §10.1: S1 55 / S2 15 / S3 10 / S4 10 / S5 10. A measure counts in the total only while it is scored
        // (not information-only, has items); the weights of what counts are scaled to 100 %.
        'weights' => [
            'sales-manager' => ['sales_revenue' => 55, 'overdue_share' => 15, 'new_paying_clients' => 10, 'offer_win_rate' => 10, 'price_discipline' => 10],
            // S15a-2 part 2 (addendum §10.1): operator O1 30 / O2 30 / O3 25 / O4 15; finance F1 25 / F2 20 / F3 20 /
            // F4 10 / F5 10 / F6 15; courier D1 40 / D2 25 / D3 20 / D4 15 (D2 is a plan KPI, completed_deliveries).
            'operator' => ['order_processing' => 30, 'dispatch_time' => 30, 'delivery_accuracy' => 25, 'website_requests' => 15],
            'finance' => ['invoicing_speed' => 25, 'payment_backlog' => 20, 'company_overdue' => 20, 'refund_turnaround' => 10, 'month_close' => 10, 'supplier_invoice_approval' => 15],
            'delivery' => ['on_time_delivery' => 40, 'completed_deliveries' => 25, 'paperwork' => 20, 'damage_rate' => 15],
            // S15a-2 part 3 (addendum §10.1): T1 30 / T2 25 / T3 15 / T4 10 / T5 10 / T6 10. The technicians' total starts
            // only when T1 and T2 are scored (pm default 4); until then T3 shows fact / plan / achievement only.
            // S15a-2 part 4 (roadmap U4, addendum §10.1): P1 25 / P2 15 / P3 20 / P4 15 / P5a 15 / P5b 10. Admins stay
            // information only (U7; A2 is the company figure): no admin weights.
            'purchase-manager' => ['backorder_cover' => 25, 'supplier_on_time' => 15, 'receipt_first_pass' => 20, 'purchase_price_change' => 15, 'supplier_invoice_review' => 15, 'supplier_invoice_first_pass' => 10],
            'technical-service' => ['repair_turnaround' => 30, 'first_time_fix' => 25, 'service_revenue' => 15, 'billing_overrides' => 10, 'pre_sale_turnaround' => 10, 'on_site_on_time' => 10],
        ],
        /*
        | Computed measures (S15a-2, App\Services\Kpi\KpiMeasures): never ledger rows, frozen in the month snapshot at
        | close. Targets are fixed here (pm default 1, not editable on screen). target_type:
        |  - at_least: score = fact ÷ target with the cap / threshold above;
        |  - not_more_than: 100 % at or under the target, falling linearly to 0 at twice the target;
        |  - info: never scored.
        | info_months: information only for this many calendar months from the later of the KPI start month and
        | first_month (the month the measure was built); always_info: information only until a later part says so.
        | basis: amount = numerator / denominator are sums of money (the card prints them before the count); count = counts.
        */
        'info_months' => 3,
        'measures' => [
            // S2: overdue share of own clients' open invoices at month end (ticket invoices excluded, addendum §2.4).
            'overdue_share' => ['roles' => ['sales-manager'], 'basis' => 'amount', 'target_type' => 'not_more_than', 'target' => 10, 'unit' => 'pct', 'first_month' => '2026-12'],
            // S4: offer win rate by value, rolling 3 months by sent date; tender offers excluded (addendum §6).
            'offer_win_rate' => ['roles' => ['sales-manager'], 'basis' => 'amount', 'target_type' => 'at_least', 'target' => 35, 'unit' => 'pct', 'first_month' => '2026-12', 'rolling_months' => 3],
            // S5 information form (addendum §7): share of paid revenue lines priced below list; scored from Part D.
            'price_discipline' => ['roles' => ['sales-manager'], 'basis' => 'amount', 'target_type' => 'not_more_than', 'target' => 5, 'unit' => 'pct', 'first_month' => '2026-12', 'always_info' => true],
            // Tender win rate (N2): information only, never scored.
            'tender_win_rate' => ['roles' => ['sales-manager'], 'basis' => 'count', 'target_type' => 'info', 'target' => null, 'unit' => 'pct', 'first_month' => '2026-12', 'always_info' => true],
            /*
            | S15a-2 part 2: operator (original review §2.2), finance (addendum §4), courier (original §2.4). sla_hours =
            | working hours (kpi.working_hours, 9 a day); team = the figure is the role's team figure, credited to every
            | user of that role; zero_is_result = no items is a result (0), not "no items"; unit pct / count / hours /
            | days; a median measure (hours / days) is scored on its median against the target.
            */
            // O1: orders accepted within 4 working hours of creation (time waiting for a credit approval excluded).
            'order_processing' => ['roles' => ['operator'], 'basis' => 'count', 'target_type' => 'at_least', 'target' => 90, 'unit' => 'pct', 'sla_hours' => 4, 'first_month' => '2026-12'],
            // O2: first delivery created within 1 working day of accept (orders with a backorder line excluded).
            'dispatch_time' => ['roles' => ['operator'], 'basis' => 'count', 'target_type' => 'at_least', 'target' => 90, 'unit' => 'pct', 'sla_hours' => 9, 'first_month' => '2026-12'],
            // O3: completed deliveries I created without a wrong-item / missing short reason.
            'delivery_accuracy' => ['roles' => ['operator'], 'basis' => 'count', 'target_type' => 'at_least', 'target' => 98, 'unit' => 'pct', 'first_month' => '2026-12'],
            // O4: website draft offers sent within 1 working day of the request (operators take no leads, T4).
            'website_requests' => ['roles' => ['operator'], 'basis' => 'count', 'target_type' => 'at_least', 'target' => 90, 'unit' => 'pct', 'sla_hours' => 9, 'first_month' => '2026-12'],
            // F1: billable items (delivery, paid ticket, service-only order) invoiced within 1 working day.
            'invoicing_speed' => ['roles' => ['finance'], 'basis' => 'count', 'target_type' => 'at_least', 'target' => 95, 'unit' => 'pct', 'sla_hours' => 9, 'first_month' => '2026-12'],
            // F2: payments waiting (unallocated or flagged) more than 2 working days at month end: team, ≤ 3 items.
            'payment_backlog' => ['roles' => ['finance'], 'basis' => 'count', 'target_type' => 'not_more_than', 'target' => 3, 'unit' => 'count', 'sla_hours' => 18, 'team' => true, 'zero_is_result' => true, 'first_month' => '2026-12'],
            // F3: company overdue share at month end (ticket invoices included): team, ≤ 10 % (the S2 limit).
            'company_overdue' => ['roles' => ['finance'], 'basis' => 'amount', 'target_type' => 'not_more_than', 'target' => 10, 'unit' => 'pct', 'team' => true, 'first_month' => '2026-12'],
            // F4: median working days from refund request to its 1C payment, ≤ 3.
            'refund_turnaround' => ['roles' => ['finance'], 'basis' => 'count', 'target_type' => 'not_more_than', 'target' => 3, 'unit' => 'days', 'sla_hours' => 27, 'first_month' => '2026-12'],
            // F5: the previous KPI month closed by working day 5: team.
            'month_close' => ['roles' => ['finance'], 'basis' => 'count', 'target_type' => 'at_least', 'target' => 100, 'unit' => 'pct', 'team' => true, 'first_month' => '2026-12'],
            // F6: median working hours from a clean supplier invoice's match to its approval / send-back, ≤ 8; three or
            // more reopened after approval in the month → score 0.
            'supplier_invoice_approval' => ['roles' => ['finance'], 'basis' => 'count', 'target_type' => 'not_more_than', 'target' => 8, 'unit' => 'hours', 'sla_hours' => 8, 'reopen_limit' => 3, 'first_month' => '2026-12'],
            // D1: my completed deliveries done on or before the planned day.
            'on_time_delivery' => ['roles' => ['delivery'], 'basis' => 'count', 'target_type' => 'at_least', 'target' => 95, 'unit' => 'pct', 'first_month' => '2026-12'],
            // D3: my completed deliveries with the recipient's name and at least one signed-note photo.
            'paperwork' => ['roles' => ['delivery'], 'basis' => 'count', 'target_type' => 'at_least', 'target' => 98, 'unit' => 'pct', 'first_month' => '2026-12'],
            // D4: my completed deliveries with a "damaged" short reason, ≤ 1 %.
            'damage_rate' => ['roles' => ['delivery'], 'basis' => 'count', 'target_type' => 'not_more_than', 'target' => 1, 'unit' => 'pct', 'first_month' => '2026-12'],
            /*
            | S15a-2 part 3: technical service (addendum §1). Every ticket is credited to the user of its last → ready row;
            | waiting for the client (awaiting_approval) or for parts (awaiting_parts) is left out of the time measures.
            */
            // T1: workshop repairs done within 3 working days (from new → diagnosing), ≥ 85 %.
            'repair_turnaround' => ['roles' => ['technical-service'], 'basis' => 'count', 'target_type' => 'at_least', 'target' => 85, 'unit' => 'pct', 'sla_hours' => 27, 'first_month' => '2026-12'],
            // T2: repairs / visits closed base_months_back months ago with no new ticket on the unit within repeat_days, ≥ 95 %.
            'first_time_fix' => ['roles' => ['technical-service'], 'basis' => 'count', 'target_type' => 'at_least', 'target' => 95, 'unit' => 'pct', 'base_months_back' => 2, 'repeat_days' => 30, 'first_month' => '2026-12'],
            // T4: lost billing, the worse of (a) tickets switched away from paid and (b) non-billable line value on paid tickets, ≤ 5 %.
            'billing_overrides' => ['roles' => ['technical-service'], 'basis' => 'count', 'target_type' => 'not_more_than', 'target' => 5, 'unit' => 'pct', 'first_month' => '2026-12'],
            // T5: pre-sale tests finished within 2 working days of the receipt approval, ≥ 90 %.
            'pre_sale_turnaround' => ['roles' => ['technical-service'], 'basis' => 'count', 'target_type' => 'at_least', 'target' => 90, 'unit' => 'pct', 'sla_hours' => 18, 'first_month' => '2026-12'],
            // T6: on-site visits done on the scheduled day, ≥ 90 %.
            'on_site_on_time' => ['roles' => ['technical-service'], 'basis' => 'count', 'target_type' => 'at_least', 'target' => 90, 'unit' => 'pct', 'first_month' => '2026-12'],
            /*
            | S15a-2 part 4: purchase manager (original review §2.6, addendum §3): information only for the first 3 months,
            | then scored with the weights above (roadmap U4). Admin (§2.7, addendum §5): A1 / A3 information only, always
            | (U7), no admin total. zero_score_at: where a ceiling's score reaches 0 when not twice the limit (P4: 0 % → +5 %).
            */
            // P1: backorder lines covered by an approved PO line, median working days from the order's accept, ≤ 2.
            'backorder_cover' => ['roles' => ['purchase-manager'], 'basis' => 'count', 'target_type' => 'not_more_than', 'target' => 2, 'unit' => 'days', 'sla_hours' => 18, 'first_month' => '2026-12'],
            // P2: PO lines fully received by the expected date as it stood at approval, ≥ 85 %.
            'supplier_on_time' => ['roles' => ['purchase-manager'], 'basis' => 'count', 'target_type' => 'at_least', 'target' => 85, 'unit' => 'pct', 'first_month' => '2026-12'],
            // P3: goods receipts approved without an admin return, ≥ 95 %.
            'receipt_first_pass' => ['roles' => ['purchase-manager'], 'basis' => 'count', 'target_type' => 'at_least', 'target' => 95, 'unit' => 'pct', 'first_month' => '2026-12'],
            // P4: price change against the product's last PO price (net of VAT, weighted by qty): 100 at ≤ 0 %, 0 at +5 %.
            'purchase_price_change' => ['roles' => ['purchase-manager'], 'basis' => 'amount', 'target_type' => 'not_more_than', 'target' => 0, 'unit' => 'pct', 'zero_score_at' => 5, 'first_month' => '2026-12'],
            // P5a: supplier invoice review (needs review → confirmed / rejected), median working hours ≤ 8; within 2 days below it.
            'supplier_invoice_review' => ['roles' => ['purchase-manager'], 'basis' => 'count', 'target_type' => 'not_more_than', 'target' => 8, 'unit' => 'hours', 'sla_hours' => 18, 'first_month' => '2026-12'],
            // P5b: confirmed matches approved without a send-back, ≥ 95 %.
            'supplier_invoice_first_pass' => ['roles' => ['purchase-manager'], 'basis' => 'count', 'target_type' => 'at_least', 'target' => 95, 'unit' => 'pct', 'first_month' => '2026-12'],
            // A1: the admins' approval queue (12 streams), share decided in time: class 1 ≤ 4 working hours, class 2 ≤ 2 days.
            'approval_turnaround' => ['roles' => ['admin'], 'basis' => 'count', 'target_type' => 'at_least', 'target' => 90, 'unit' => 'pct', 'class1_hours' => 4, 'class2_hours' => 18, 'team' => true, 'first_month' => '2026-12', 'always_info' => true],
            // A3: registrations approved / rejected within 1 working day, ≥ 90 %.
            'registration_decisions' => ['roles' => ['admin'], 'basis' => 'count', 'target_type' => 'at_least', 'target' => 90, 'unit' => 'pct', 'sla_hours' => 9, 'team' => true, 'first_month' => '2026-12', 'always_info' => true],
        ],
        // Working hours for time-based measures (Asia/Tashkent): ISO weekdays, start and end; public holidays are a list
        // of Y-m-d dates in the Setting below (empty until the user fills it, pm default 5).
        'working_hours' => ['days' => [1, 2, 3, 4, 5], 'start' => '09:00', 'end' => '18:00'],
        'holidays_setting' => 'kpi.holidays',
        'start_month_setting' => 'kpi.start_month',
        // Month close (design review m1): the 1C payments import (every 30 min) counts as stuck after this many hours
        // without a successful run.
        'import_stale_hours' => 3,
    ],

    /*
    | Tenders (S15, review §1.5 / §1.7).
    |  - files: documents on the private disk under tenders/{id}/; the MIME type is checked on the server, the
    |    extension must match the list too; ZIPs are never unpacked.
    |  - reminder_hours: Telegram to the manager this many hours before the deadline while preparing; only the
    |    latest threshold that is due is sent (marker column per threshold).
    |  - due_soon_hours: "Muddati yaqin" chip and the sidebar badge (deadline within this many hours, or passed).
    */
    'tenders' => [
        'files' => [
            'disk' => 'local',
            'max_files' => 20,
            'max_kb' => 20480,
            'mimes' => [
                'pdf' => ['application/pdf'],
                'doc' => ['application/msword', 'application/vnd.ms-office', 'application/CDFV2'],
                'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
                'xls' => ['application/vnd.ms-excel', 'application/vnd.ms-office', 'application/CDFV2'],
                'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
                'jpg' => ['image/jpeg'],
                'jpeg' => ['image/jpeg'],
                'png' => ['image/png'],
                'zip' => ['application/zip', 'application/x-zip-compressed'],
            ],
        ],
        'reminder_hours' => ['3d' => 72, '1d' => 24, '3h' => 3],
        'due_soon_hours' => 72,
    ],

    /*
    | Tasks (S15 T1–T3, review §3).
    |  - default_time: the due time when only a date is given (Asia/Tashkent).
    |  - remind_minutes: the Telegram reminder to the assignee this long before the due.
    |  - overdue_notice_at: the daily time the overdue notice goes out (once per due).
    */
    'tasks' => [
        'default_time' => '18:00',
        'remind_minutes' => 60,
        'overdue_notice_at' => '09:00',
    ],

    /*
    | Service tickets and the equipment register (S14).
    |  - pre_sale_testing_required_for: unit conditions that get a pre-sale test ticket when their goods receipt is
    |    approved (R2); the unit is held until the test passes.
    |  - slip_photos: photos of the signed handover slip (≤ 3, private disk, as delivery photos).
    |  - parts_waiting_flag_days: "Qismlar · N kun" turns red from this many days (E8).
    |  - manual_price_warning_pct: a manual line price more than this % below the resolved one gets an amber warning.
    */
    'service' => [
        'pre_sale_testing_required_for' => ['used', 'refurbished'],
        'slip_photos' => ['max' => 3, 'max_kb' => 5120, 'mimes' => ['image/jpeg', 'image/png', 'image/webp'], 'disk' => 'local'],
        'parts_waiting_flag_days' => 14,
        'manual_price_warning_pct' => 20,
    ],

    /*
    | Company card edit scope (S8, user 2026-11-04): these roles edit every client card; anyone else with
    | customers.manage (sales-manager) edits only their own clients (manager = them) and unassigned ones. Every role
    | with customers.view still sees all clients. Suppliers have no scope (suppliers.manage edits them all).
    */
    'company_edit_all' => ['admin', 'operator'],

    /*
    | Bank account numbers in full (S8 Q4): these roles; everyone else sees the bank and the last 4 digits.
    */
    'bank_numbers_visible_to' => ['admin', 'finance', 'purchase-manager'],

    /*
    | Purchase orders (S12, user 2026-11-16). Prices, line amounts and totals (our cost) only for these roles (D2);
    | every other role with purchase-orders.view sees POs without money (PurchaseOrderPolicy::viewMoney,
    | PurchaseOrderView). No own-records scope on POs. Currencies: UZS only in S12 (D1).
    */
    'purchase_orders' => [
        'money_visible_to' => ['admin', 'purchase-manager', 'finance'],
        'currencies' => ['UZS'],
        // Receipt expenses (S12 B1): VAT 12% or 0% only (customs duty / fee at 0%; import VAT is not an expense).
        'expense_vat_rates' => [12, 0],
        // A received date further back than this many days gets a warning (the 1C period may be closed, G20a).
        'receipt_backdate_warning_days' => 7,
    ],

    /*
    | Investment agreements (S12b): the optional scan of the signed paper (G8) on the private disk, one file per
    | agreement (a new upload replaces it).
    */
    'investments' => [
        'scan' => [
            'disk' => 'local',
            'max_kb' => 10240,
            'mimes' => ['application/pdf', 'image/jpeg', 'image/png'],
        ],
    ],

    'groups' => [
        // S15 D2: Tasks under the dashboard (personal work for every staff role). S15a K1: KPI third.
        'overview' => ['dashboard', 'tasks', 'kpi'],
        'leads' => ['leads'],
        'catalog' => ['categories', 'products', 'brands', 'price-types'],
        'sales' => ['customers', 'registrations', 'price-agreements', 'offers', 'orders', 'deliveries', 'tenders'],
        // S12 G39: Purchasing between Sales and Operations; Suppliers moved here from Sales.
        // S14 C1: Service between Sales and Purchasing; the parts list for service under Purchasing.
        'service' => ['service-tickets', 'equipment'],
        'purchasing' => ['suppliers', 'purchase-orders', 'goods-receipts', 'supplier-invoices', 'service-parts'],
        'operations' => ['payments', 'invoices', 'e-documents', 'refunds', 'investments'],
        'website' => ['website-banners', 'website-posts', 'website-pages', 'website-appearance'],
        'integrations' => ['sync-1c', 'telegram'],
        'team' => ['users', 'settings'],
    ],

    'sections' => [
        'dashboard' => ['icon' => 'dashboard', 'ability' => null],
        // App\Livewire\Crm\Leads\{Index,Show} (2026-10-23): own + unassigned, admin all (document_visibility.leads).
        'leads' => ['icon' => 'leads', 'ability' => 'leads.view'],
        // App\Livewire\Crm\Categories\{Index,Form} (Storefront Phase 2a, 2026-10-29): editing needs categories.manage (admin).
        'categories' => ['icon' => 'categories', 'ability' => 'categories.view'],
        // App\Livewire\Crm\Products\{Index,Form} (S7, 2026-11-04): editing needs products.manage (admin, operator).
        'products' => ['icon' => 'products', 'ability' => 'products.view'],
        'brands' => ['icon' => 'brands', 'ability' => 'brands.manage', 'columns' => ['name', 'products']],
        'price-types' => ['icon' => 'price-types', 'ability' => 'price-types.view', 'columns' => ['name', 'code']],
        // S8 (user, 2026-11-05): App\Livewire\Crm\Clients\Index in customers / suppliers mode; the card is crm.clients.show.
        'customers' => ['icon' => 'customers', 'ability' => 'customers.view'],
        // Suppliers (S8), in the Purchasing group since S12.
        'suppliers' => ['icon' => 'truck', 'ability' => 'suppliers.view'],
        // S12: App\Livewire\Crm\Purchasing\PurchaseOrders\* (money only for D2 roles) and GoodsReceipts\* (approval: admin).
        'purchase-orders' => ['icon' => 'orders', 'ability' => 'purchase-orders.view'],
        'goods-receipts' => ['icon' => 'archive', 'ability' => 'goods-receipts.view'],
        // S13 Part C: App\Livewire\Crm\Purchasing\SupplierInvoices\* (admin, purchase manager, finance); badge per role.
        'supplier-invoices' => ['icon' => 'invoices', 'ability' => 'supplier-invoices.view'],
        // S14 Part B: App\Livewire\Crm\Service\Tickets\* (service-tickets.view, own clients for sales managers),
        // App\Livewire\Crm\Service\Equipment\* (equipment.view; edits equipment.manage) and the parts list for service
        // (Gate service-parts.nav: purchase managers, technical service, admin; the page itself service-parts.view, C19).
        'service-tickets' => ['icon' => 'wrench', 'ability' => 'service-tickets.view'],
        'equipment' => ['icon' => 'cpu', 'ability' => 'equipment.view'],
        'service-parts' => ['icon' => 'box', 'ability' => 'service-parts.nav'],
        // Telegram Mini App registrations waiting for review (App\Livewire\Crm\Registrations\Index).
        'registrations' => ['icon' => 'customers', 'ability' => 'registrations.view'],
        // App\Livewire\Crm\PriceAgreements\{Index,Show} (S8); activating needs price-agreements.activate (admin).
        'price-agreements' => ['icon' => 'price-agreements', 'ability' => 'price-agreements.view'],
        'offers' => ['icon' => 'offers', 'ability' => 'offers.view'],
        'orders' => ['icon' => 'orders', 'ability' => 'orders.view'],
        'deliveries' => ['icon' => 'deliveries', 'ability' => 'deliveries.view'],
        // S15 Part B: App\Livewire\Crm\Tenders\{Index,Form,Show} (admin, sales managers in scope) and
        // App\Livewire\Crm\Tasks\{Index,RecordTasks} (every staff role; assignee or author, admin all).
        'tenders' => ['icon' => 'tenders', 'ability' => 'tenders.view'],
        'tasks' => ['icon' => 'tasks', 'ability' => 'tasks.view'],
        // S15a Part B: App\Livewire\Crm\Kpi\{Mine,Team,Person,Plans,Close,Export} (every staff role reads its own; admin +
        // finance everyone's; the sidebar link lands per K5, KpiScreens::landingRoute()).
        'kpi' => ['icon' => 'kpi', 'ability' => 'kpi.view'],
        // S11 Part B: App\Livewire\Crm\Payments\{Index,Show} (admin, finance); from 1C only.
        'payments' => ['icon' => 'payments', 'ability' => 'payments.view'],
        // S11 Part A: App\Livewire\Crm\Invoices\{Index,Show}; creating / issuing / cancelling needs client-invoices.manage.
        'invoices' => ['icon' => 'invoices', 'ability' => 'client-invoices.view'],
        // S13b: App\Livewire\Crm\EDocuments\{Index,Show} (admin, finance): e-documents read from the operator; badge =
        // unmatched ones.
        'e-documents' => ['icon' => 'file', 'ability' => 'e-documents.view'],
        'refunds' => ['icon' => 'refunds', 'ability' => 'refunds.view'],
        // S12b Part C: App\Livewire\Crm\Investments\* (admin, finance); one combined "waiting for me" badge.
        'investments' => ['icon' => 'trend', 'ability' => 'investments.view'],
        // Website group (S6, user 2026-11-04): App\Livewire\Crm\Website\*; editing needs website.manage (admin only).
        'website-banners' => ['icon' => 'image', 'ability' => 'website.view', 'route' => 'crm.website.banners'],
        'website-posts' => ['icon' => 'newspaper', 'ability' => 'website.view', 'route' => 'crm.website.posts'],
        'website-pages' => ['icon' => 'file', 'ability' => 'website.view', 'route' => 'crm.website.pages'],
        'website-appearance' => ['icon' => 'palette', 'ability' => 'website.view', 'route' => 'crm.website.appearance'],
        'sync-1c' => ['icon' => 'sync', 'ability' => 'integrations.view'],
        // Read-only Telegram conversations (App\Livewire\Crm\Telegram\{Index,Show}); admin and sales-manager.
        'telegram' => ['icon' => 'telegram', 'ability' => 'telegram-conversations.view'],
        'users' => ['icon' => 'users', 'ability' => 'users.manage'],
        'settings' => ['icon' => 'settings', 'ability' => 'settings.manage'],
    ],

    /*
    | Deliveries (S10 F6): units (as 1C sends them, compared lower-case, trailing dot ignored) whose quantities are
    | whole numbers only, on a delivery line and on what the client accepted. Every other unit (m, kg, …) allows
    | 3 decimals.
    */
    'whole_number_units' => [
        'pcs', 'pc', 'piece', 'unit', 'dona', 'шт', 'штука',
        'roll', 'rulon', 'рулон',
        'box', 'quti', 'коробка', 'кор',
        'pack', 'qadoq', 'упаковка', 'упак', 'уп',
        'set', 'komplekt', 'комплект', 'компл',
    ],

    /*
    | Deliveries (S10): a courier sees deliveries assigned to them while pending, and completed or cancelled ones for
    | this many days after completion / cancellation.
    */
    'courier_completed_days' => 30,

    /*
    | Signed waybill photos on a delivery (F32): at most this many, each up to max_kb, jpg/png/webp, private disk.
    */
    'delivery_photos' => ['max' => 3, 'max_kb' => 5120, 'mimes' => ['image/jpeg', 'image/png', 'image/webp'], 'disk' => 'local'],

];
