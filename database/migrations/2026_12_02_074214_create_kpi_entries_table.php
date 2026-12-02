<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The KPI ledger (S15a Part A review §5.1): append-only plus / minus rows per source and KPI code, written only by
 * App\Services\Kpi\KpiEvaluator. There is no update or delete path in the code, and the database refuses one too:
 *  - a row may not be inserted into a closed month (kpi_months.closed_at set);
 *  - no row may be deleted, and its money / period / identity columns never change (only the nullable references
 *    user_id, company_id, service_ticket_id, caused_by may become null when that record is deleted).
 * Opening rows (go-live backfill, bank date before the KPI start month) have no period and are excluded from totals.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('kpi_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('kpi_source_id')->constrained()->restrictOnDelete();
            $table->string('kpi_code', 32);
            // Morph-map alias: order | client_invoice (a service-ticket invoice).
            $table->string('source_type', 32);
            $table->char('source_id', 26);
            $table->unsignedInteger('seq');
            $table->unsignedInteger('streak');
            $table->char('service_ticket_id', 26)->nullable();
            $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
            // null = company total only (order without a manager, U9; ticket without a → ready user).
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('user_name')->nullable();
            // Signed: plus or minus, whole UZS incl. VAT (Q1); amount_net = excl. VAT (pro-rata for part rows).
            $table->decimal('amount', 15, 2);
            $table->decimal('amount_net', 15, 2);
            $table->string('kind', 16);
            // YYYY-MM (Tashkent); null only for opening rows ("before start").
            $table->char('period', 7)->nullable();
            // Month reason (App\Enums\KpiPeriodReason).
            $table->string('reason', 16);
            // Event reason (App\Enums\KpiCause): order_paid / repaid / repair_paid / fee_only / onec_cancelled /
            // onec_lowered / payer_changed / allocation_removed / invoice_cancelled, with finance's free text.
            $table->string('cause', 32);
            $table->text('cause_text')->nullable();
            // The completing payment of a plus (latest bank date), or the payment whose allocation left for a minus.
            $table->char('payment_id', 26)->nullable();
            $table->string('payment_number', 32)->nullable();
            // This plus made its company a new paying client (no other counted sales streak at the time, S3).
            $table->boolean('new_client')->default(false);
            // When the trigger fired (M7), the bank date used for a plus, the plus this minus takes back.
            $table->timestamp('event_at');
            $table->date('bank_date')->nullable();
            $table->foreignId('reverses_entry_id')->nullable()->constrained('kpi_entries')->restrictOnDelete();
            $table->string('trigger', 32)->nullable();
            // Who caused it (the allocator, the invoice issuer…); null = 1C / system.
            $table->foreignId('caused_by')->nullable()->constrained('users')->nullOnDelete();
            // The credited user caused the row themselves (multi-role / admin allocation; listed at month close).
            $table->boolean('self_caused')->default(false);
            $table->json('meta')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(['source_type', 'source_id', 'seq'], 'kpi_entries_source_seq_unique');
            $table->index(['period', 'kpi_code', 'user_id'], 'kpi_entries_period_code_user_index');
            $table->index(['company_id', 'kpi_code', 'id'], 'kpi_entries_company_code_index');
            $table->index(['user_id', 'period'], 'kpi_entries_user_period_index');
        });

        $this->createGuards();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('kpi_entries');
    }

    /**
     * The database-level half of "no row in a closed month" and "append-only" (review §5.1, test 17 / 24): every
     * column is frozen except the references a deleted record nulls (FK ON DELETE SET NULL), which may only become NULL.
     */
    private function createGuards(): void
    {
        $frozen = ['kpi_source_id', 'kpi_code', 'source_type', 'source_id', 'seq', 'streak', 'user_name', 'amount',
            'amount_net', 'kind', 'period', 'reason', 'cause', 'cause_text', 'payment_id', 'payment_number', 'new_client',
            'event_at', 'bank_date', 'reverses_entry_id', 'trigger', 'self_caused', 'created_at'];
        $nullOnly = ['user_id', 'company_id', 'caused_by', 'service_ticket_id'];

        match (DB::getDriverName()) {
            'sqlite' => $this->sqliteGuards($frozen, $nullOnly),
            'mysql', 'mariadb' => $this->mysqlGuards($frozen, $nullOnly),
            default => null,
        };
    }

    /**
     * @param  list<string>  $frozen
     * @param  list<string>  $nullOnly
     */
    private function sqliteGuards(array $frozen, array $nullOnly): void
    {
        $changed = implode(' OR ', [
            ...array_map(fn (string $column): string => "NEW.{$column} IS NOT OLD.{$column}", $frozen),
            ...array_map(fn (string $column): string => "(NEW.{$column} IS NOT OLD.{$column} AND NEW.{$column} IS NOT NULL)", $nullOnly),
        ]);

        DB::unprepared("CREATE TRIGGER kpi_entries_closed_month BEFORE INSERT ON kpi_entries
            WHEN NEW.period IS NOT NULL AND EXISTS (SELECT 1 FROM kpi_months WHERE period = NEW.period AND closed_at IS NOT NULL)
            BEGIN SELECT RAISE(ABORT, 'KPI month is closed'); END");
        DB::unprepared("CREATE TRIGGER kpi_entries_no_update BEFORE UPDATE ON kpi_entries
            WHEN {$changed}
            BEGIN SELECT RAISE(ABORT, 'KPI ledger rows are append-only'); END");
        DB::unprepared("CREATE TRIGGER kpi_entries_no_delete BEFORE DELETE ON kpi_entries
            BEGIN SELECT RAISE(ABORT, 'KPI ledger rows are append-only'); END");
    }

    /**
     * @param  list<string>  $frozen
     * @param  list<string>  $nullOnly
     */
    private function mysqlGuards(array $frozen, array $nullOnly): void
    {
        $changed = implode(' OR ', [
            ...array_map(fn (string $column): string => "NOT (NEW.{$column} <=> OLD.{$column})", $frozen),
            ...array_map(fn (string $column): string => "(NOT (NEW.{$column} <=> OLD.{$column}) AND NEW.{$column} IS NOT NULL)", $nullOnly),
        ]);

        DB::unprepared("CREATE TRIGGER kpi_entries_closed_month BEFORE INSERT ON kpi_entries FOR EACH ROW
            BEGIN
                IF NEW.period IS NOT NULL AND EXISTS (SELECT 1 FROM kpi_months WHERE period = NEW.period AND closed_at IS NOT NULL) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'KPI month is closed';
                END IF;
            END");
        DB::unprepared("CREATE TRIGGER kpi_entries_no_update BEFORE UPDATE ON kpi_entries FOR EACH ROW
            BEGIN
                IF {$changed} THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'KPI ledger rows are append-only';
                END IF;
            END");
        DB::unprepared("CREATE TRIGGER kpi_entries_no_delete BEFORE DELETE ON kpi_entries FOR EACH ROW
            BEGIN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'KPI ledger rows are append-only';
            END");
    }
};
