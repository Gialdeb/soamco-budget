<?php

use App\Http\Resources\CreditDebtItemResource;
use App\Models\CounterpartyObligation;
use App\Models\CounterpartyRelation;
use App\Models\CreditDebtItem;
use App\Models\TrackedItem;
use App\Models\User;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->party = TrackedItem::create(['user_id' => $this->user->id, 'name' => 'Anna', 'slug' => 'anna', 'is_active' => true, 'is_shared_expense_counterpart' => true]);
    $this->item = CreditDebtItem::factory()->create(['user_id' => $this->user->id, 'counterparty_id' => $this->party->id, 'total_amount' => '80.00']);
});

test('an obligation belonging to another relation is ignored', function () {
    $foreign = new CounterpartyObligation;
    $foreign->setRelation('relation', new CounterpartyRelation(['user_id' => User::factory()->create()->id, 'counterparty_id' => $this->party->id, 'currency_code' => 'EUR']));
    $this->item->setRelation('activeCommonObligation', $foreign);

    $data = (new CreditDebtItemResource($this->item))->resolve(request());

    expect($data['common_relation_uuid'])->toBeNull()
        ->and($data['compensated_amount'])->toBe('0.00')
        ->and($data['remaining_amount'])->toBe('80.00')
        ->and($data['status'])->toBe('open');
});

test('the eager loaded common relation matching the currency is linked', function () {
    CounterpartyRelation::factory()->create(['user_id' => $this->user->id, 'counterparty_id' => $this->party->id, 'currency_code' => 'USD', 'activated_at' => now()]);
    $relation = CounterpartyRelation::factory()->create(['user_id' => $this->user->id, 'counterparty_id' => $this->party->id, 'activated_at' => now()]);
    $item = CreditDebtItem::query()->with(['activeCommonObligation', 'counterparty.activeCommonRelations'])->findOrFail($this->item->id);

    expect((new CreditDebtItemResource($item))->resolve(request())['common_relation_uuid'])->toBe($relation->uuid);
});

test('remaining amount comes from the common obligation when it was not eager loaded', function () {
    config(['features.credits_debts.enabled' => true]);
    $relation = CounterpartyRelation::factory()->create(['user_id' => $this->user->id, 'counterparty_id' => $this->party->id, 'activated_at' => now()]);
    $item = CreditDebtItem::factory()->create(['user_id' => $this->user->id, 'counterparty_id' => $this->party->id, 'total_amount' => '55.00']);

    $data = (new CreditDebtItemResource($item->fresh()))->resolve(request());

    expect($data['remaining_amount'])->toBe('55.00')
        ->and($data['paid_amount'])->toBe('0.00')
        ->and($data['common_relation_uuid'])->toBe($relation->uuid);
});
