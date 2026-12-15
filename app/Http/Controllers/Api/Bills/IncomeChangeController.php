<?php

namespace App\Http\Controllers\Api\Bills;

use App\Http\Controllers\Controller;
use App\Models\Bills\CuIncomeChange;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class IncomeChangeController extends Controller
{
    /** Largest value decimal(10,2) can hold. */
    private const MAX_CHANGE = 99999999.99;

    public function index(): JsonResponse
    {
        $items = CuIncomeChange::query()
            ->orderBy('paycheck_date')
            ->orderBy('id')
            ->get()
            ->map(fn (CuIncomeChange $row) => $this->serialize($row))
            ->values();

        return response()->json(['success' => true, 'items' => $items]);
    }

    public function store(Request $request): JsonResponse
    {
        if (! $request->isMethod('post')) {
            return $this->error('Method not allowed', 405);
        }

        $payload = $this->validatedPayload($request);
        if ($payload instanceof JsonResponse) {
            return $payload;
        }

        $row = CuIncomeChange::query()->create($payload);

        return response()->json(['success' => true, 'item' => $this->serialize($row)]);
    }

    public function update(Request $request): JsonResponse
    {
        if (! $request->isMethod('post')) {
            return $this->error('Method not allowed', 405);
        }

        $row = $this->findRow($request);
        if ($row instanceof JsonResponse) {
            return $row;
        }

        $payload = $this->validatedPayload($request);
        if ($payload instanceof JsonResponse) {
            return $payload;
        }

        $row->fill($payload)->save();

        return response()->json(['success' => true, 'item' => $this->serialize($row)]);
    }

    public function destroy(Request $request): JsonResponse
    {
        if (! $request->isMethod('post')) {
            return $this->error('Method not allowed', 405);
        }

        $row = $this->findRow($request);
        if ($row instanceof JsonResponse) {
            return $row;
        }

        $row->delete();

        return response()->json(['success' => true]);
    }

    private function findRow(Request $request): CuIncomeChange|JsonResponse
    {
        $id = (int) $request->input('id', 0);
        if ($id <= 0) {
            return $this->error('id is required.', 400);
        }

        return CuIncomeChange::query()->find($id) ?? $this->error('Income change not found.', 404);
    }

    /**
     * @return array{paycheck_date: string, income_change: float}|JsonResponse
     */
    private function validatedPayload(Request $request): array|JsonResponse
    {
        $date = $request->input('paycheck_date');
        if (! is_string($date)
            || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $parts)
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return $this->error('paycheck_date is required (YYYY-MM-DD).', 400);
        }

        if (! in_array($parts[3], ['01', '15'], true)) {
            return $this->error('paycheck_date must be the 1st or the 15th.', 400);
        }

        $change = $request->input('income_change');
        if (! is_numeric($change)) {
            return $this->error('income_change must be a number.', 400);
        }

        $change = round((float) $change, 2);
        if ($change == 0 || abs($change) > self::MAX_CHANGE) {
            return $this->error('income_change must be a non-zero amount.', 400);
        }

        return ['paycheck_date' => $date, 'income_change' => $change];
    }

    private function error(string $message, int $status): JsonResponse
    {
        return response()->json(['success' => false, 'error' => $message], $status);
    }

    /**
     * @return array{id: int, paycheck_date: string, income_change: float}
     */
    private function serialize(CuIncomeChange $row): array
    {
        return [
            'id' => (int) $row->id,
            'paycheck_date' => $row->paycheck_date->format('Y-m-d'),
            'income_change' => round((float) $row->income_change, 2),
        ];
    }
}
