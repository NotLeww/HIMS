<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;

return new class extends Migration
{
    private const FINANCE_ROLE = 'finance_reviewer';

    public function up(): void
    {
        DB::transaction(function (): void {
            $chains = DB::table('approval_chains')
                ->where('chain_type', 'purchase_order')
                ->where('status', 'pending')
                ->whereExists(function ($query): void {
                    $query->selectRaw('1')
                        ->from('purchase_orders')
                        ->whereColumn('purchase_orders.id', 'approval_chains.target_id')
                        ->whereIn('purchase_orders.status', ['submitted', 'pending_approval']);
                })
                ->get(['id', 'total_commitment_amount']);

            foreach ($chains as $chain) {
                $hasFinanceStep = DB::table('approval_steps')
                    ->where('approval_chain_id', $chain->id)
                    ->where('required_role', self::FINANCE_ROLE)
                    ->exists();

                $firstPendingStep = DB::table('approval_steps')
                    ->where('approval_chain_id', $chain->id)
                    ->where('status', 'pending')
                    ->orderBy('step_number')
                    ->first();

                if ($hasFinanceStep || ! $firstPendingStep) {
                    continue;
                }

                $now = Carbon::now();
                DB::table('approval_steps')
                    ->where('approval_chain_id', $chain->id)
                    ->where('status', 'pending')
                    ->where('step_number', '>=', $firstPendingStep->step_number)
                    ->update([
                        'step_number' => DB::raw('step_number + 1'),
                        'updated_at' => $now,
                    ]);

                DB::table('approval_steps')->insert([
                    'approval_chain_id' => $chain->id,
                    'step_number' => $firstPendingStep->step_number,
                    'required_role' => self::FINANCE_ROLE,
                    'status' => 'pending',
                    'threshold_min' => 0,
                    'threshold_max' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        });
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            $financeSteps = DB::table('approval_steps')
                ->where('required_role', self::FINANCE_ROLE)
                ->get(['id', 'approval_chain_id', 'step_number', 'status']);

            if ($financeSteps->contains(fn ($step): bool => $step->status !== 'pending')) {
                throw new RuntimeException('Cannot roll back Finance approval steps after a Finance decision has been recorded.');
            }

            foreach ($financeSteps as $step) {
                DB::table('approval_steps')->where('id', $step->id)->delete();
                DB::table('approval_steps')
                    ->where('approval_chain_id', $step->approval_chain_id)
                    ->where('status', 'pending')
                    ->where('step_number', '>', $step->step_number)
                    ->update([
                        'step_number' => DB::raw('step_number - 1'),
                        'updated_at' => Carbon::now(),
                    ]);
            }
        });
    }
};
