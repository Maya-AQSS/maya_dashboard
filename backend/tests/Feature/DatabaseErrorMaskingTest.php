<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

it('el error de una consulta no lleva sus valores', function () {
    expect(fn () => DB::select('select * from tabla_inexistente where dni = ?', ['00000000T']))
        ->toThrow(function (QueryException $e) {
            expect($e->getMessage())->toContain('tabla_inexistente')->not->toContain('00000000T');
        });
});
