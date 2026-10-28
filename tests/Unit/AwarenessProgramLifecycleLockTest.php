<?php

use App\Services\AwarenessProgramLifecycleLock;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class);

test('Awareness Program lock requires an active PostgreSQL transaction', function () {
    expect(fn () => app(AwarenessProgramLifecycleLock::class)->lock(1))->toThrow(LogicException::class);
});

test('Awareness Program lock rejects invalid advisory keys inside a transaction', function (int $id) {
    DB::beginTransaction();
    try {
        expect(fn () => app(AwarenessProgramLifecycleLock::class)->lock($id))->toThrow(LogicException::class);
    } finally {
        DB::rollBack();
    }
})->with([0, -1, 2_147_483_648]);
