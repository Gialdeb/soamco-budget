<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * History stays append-only, except for the records listed in
 * `erasure_permits` while their owner's account is being deleted.
 */
return new class extends Migration
{
    /** @var array<string, string> Tables keyed to their delete trigger. */
    private const RELATION_HISTORY = [
        'counterparty_obligations' => 'counterparty_obligations_no_delete',
        'counterparty_payments' => 'counterparty_payments_no_delete',
        'counterparty_ledger_entries' => 'counterparty_ledger_entries_no_delete',
        'counterparty_allocation_entries' => 'counterparty_allocation_entries_no_delete',
        'counterparty_operations' => 'cp_operations_no_delete',
        'counterparty_source_links' => 'cp_source_links_no_delete',
    ];

    public function up(): void
    {
        Schema::create('erasure_permits', function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 20);
            $table->unsignedBigInteger('record_id');
            $table->unique(['kind', 'record_id']);
        });

        foreach (self::RELATION_HISTORY as $table => $trigger) {
            $this->replaceTrigger($trigger, 'delete', $table, "kind = 'relation' AND record_id = OLD.relation_id", 'Counterparty history is append-only');
        }

        // An alias on someone else's catalog is reassigned, hence the update.
        foreach (['update', 'delete'] as $operation) {
            $this->replaceTrigger("tracked_item_alias_no_{$operation}", $operation, 'tracked_item_aliases', "kind = 'alias' AND record_id = OLD.id", 'Tracked item aliases are immutable');
        }
    }

    public function down(): void
    {
        foreach (self::RELATION_HISTORY as $table => $trigger) {
            $this->replaceTrigger($trigger, 'delete', $table, null, 'Counterparty history is append-only');
        }

        foreach (['update', 'delete'] as $operation) {
            $this->replaceTrigger("tracked_item_alias_no_{$operation}", $operation, 'tracked_item_aliases', null, 'Tracked item aliases are immutable');
        }

        Schema::dropIfExists('erasure_permits');
    }

    private function replaceTrigger(string $trigger, string $operation, string $table, ?string $permit, string $message): void
    {
        $permitted = $permit === null ? null : "EXISTS (SELECT 1 FROM erasure_permits WHERE {$permit})";

        match (DB::getDriverName()) {
            'sqlite' => $this->replaceSqlite($trigger, $operation, $table, $permitted, $message),
            'pgsql' => $this->replacePostgres($trigger, $operation, $table, $permitted, $message),
            'mysql', 'mariadb' => $this->replaceMysql($trigger, $operation, $table, $permitted, $message),
            default => throw new RuntimeException('Unsupported database for append-only history.'),
        };
    }

    private function replaceSqlite(string $trigger, string $operation, string $table, ?string $permitted, string $message): void
    {
        $when = $permitted === null ? '' : "WHEN NOT {$permitted}";

        DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
        DB::unprepared("CREATE TRIGGER {$trigger} BEFORE {$operation} ON {$table} {$when} BEGIN SELECT RAISE(ABORT, '{$message}'); END");
    }

    private function replacePostgres(string $trigger, string $operation, string $table, ?string $permitted, string $message): void
    {
        $allow = $permitted === null ? '' : "IF {$permitted} THEN RETURN ".($operation === 'delete' ? 'OLD' : 'NEW').'; END IF;';

        DB::unprepared("CREATE OR REPLACE FUNCTION {$trigger}_guard() RETURNS trigger AS \$\$ BEGIN {$allow} RAISE EXCEPTION '{$message}' USING ERRCODE = '23514'; END; \$\$ LANGUAGE plpgsql");
        DB::unprepared("DROP TRIGGER IF EXISTS {$trigger} ON {$table}");
        DB::unprepared("CREATE TRIGGER {$trigger} BEFORE {$operation} ON {$table} FOR EACH ROW EXECUTE FUNCTION {$trigger}_guard()");
    }

    private function replaceMysql(string $trigger, string $operation, string $table, ?string $permitted, string $message): void
    {
        $signal = "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$message}';";
        $body = $permitted === null ? $signal : "BEGIN IF NOT {$permitted} THEN {$signal} END IF; END";

        DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
        DB::unprepared("CREATE TRIGGER {$trigger} BEFORE {$operation} ON {$table} FOR EACH ROW {$body}");
    }
};
