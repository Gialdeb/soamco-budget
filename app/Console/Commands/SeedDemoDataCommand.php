<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Demo\DemoDataGenerator;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Support\Facades\DB;

class SeedDemoDataCommand extends Command
{
    use ConfirmableTrait;

    protected $signature = 'demo:seed
        {--email=demo@soamco.test : Email of the demo user; a partner user is created next to it}
        {--password=Demo@123! : Password of both demo users}
        {--fresh : Delete the existing demo users and their data first}
        {--force : Skip the confirmation asked in production}';

    protected $description = 'Create coherent demo data for every area of the application';

    public function handle(DemoDataGenerator $generator): int
    {
        if (! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        $email = mb_strtolower((string) $this->option('email'));
        $partnerEmail = 'partner.'.$email;
        $existing = User::query()->whereIn('email', [$email, $partnerEmail])->get();

        if ($existing->isNotEmpty() && ! $this->option('fresh')) {
            $this->error('Demo users already exist. Use --fresh to recreate them.');

            return self::FAILURE;
        }

        // Nothing leaves the machine while demo data is being created.
        config([
            'mail.default' => 'array',
            'queue.default' => 'sync',
            'broadcasting.default' => 'null',
        ]);

        DB::transaction(function () use ($existing, $generator, $email, $partnerEmail): void {
            $existing->each(fn (User $user) => $this->deleteDemoUser($user));

            $generator->generate($email, $partnerEmail, (string) $this->option('password'));
        });

        if (! config('features.credits_debts.enabled')) {
            $this->warn('Credits and debts skipped: the feature is disabled.');
        }

        $this->info("Demo data ready: {$email} and {$partnerEmail}, password {$this->option('password')}");

        return self::SUCCESS;
    }

    /**
     * Some records restrict the deletion of their owner, so they go first.
     * Counterparty history is append-only and cannot be removed this way.
     */
    private function deleteDemoUser(User $user): void
    {
        $compounds = DB::table('compound_recurring_entries')->where('user_id', $user->id)->pluck('id');
        DB::table('compound_recurring_components')->whereIn('compound_recurring_entry_id', $compounds)->delete();
        DB::table('compound_recurring_entries')->whereIn('id', $compounds)->delete();

        $employments = DB::table('salary_employments')->where('user_id', $user->id)->pluck('id');
        DB::table('salary_occurrence_details')->whereIn('salary_employment_id', $employments)->delete();
        DB::table('salary_schedules')->whereIn('salary_employment_id', $employments)->delete();
        DB::table('salary_employments')->whereIn('id', $employments)->delete();

        DB::table('budgets')->where('user_id', $user->id)->delete();
        DB::table('credit_debt_items')->where('user_id', $user->id)->delete();

        $user->delete();
    }
}
