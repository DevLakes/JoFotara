<?php

use JBadarneh\JoFotara\Compliance\Support\Decimal;

test('floats and malformed numbers are refused', function (string $value) {
    expect(fn () => Decimal::of($value))->toThrow(InvalidArgumentException::class);
})->with(['', ' 1', '1 ', "1\n", '1e3', '1,000', '.5', '5.', '+1', '--1', 'NAN', '0x1', '١']);

test('a float argument is a type error under strict types', function () {
    $method = new ReflectionMethod(Decimal::class, 'of');
    expect((string) $method->getParameters()[0]->getType())->not->toContain('float');
});

test('arithmetic is exact where floats are not', function () {
    expect((string) Decimal::of('0.1')->plus('0.2'))->toBe('0.3')
        ->and((string) Decimal::of('3')->times('1.15')->minus('3.45'))->toBe('0.00')
        ->and((string) Decimal::of('99999999999999999999.99')->plus('0.01'))->toBe('100000000000000000000.00')
        ->and((string) Decimal::of('1')->dividedBy('3', 9))->toBe('0.333333333')
        ->and((string) Decimal::of('2')->dividedBy('3', 9))->toBe('0.666666667');
});

test('rounding is half away from zero', function (string $value, int $scale, string $expected) {
    expect(Decimal::of($value)->toFixed($scale))->toBe($expected);
})->with([
    ['2.5', 0, '3'], ['-2.5', 0, '-3'], ['2.4999', 0, '2'], ['0.0005', 3, '0.001'], ['0.00049', 3, '0.000'],
    ['-0.0004', 3, '0.000'], ['9.9995', 3, '10.000'], ['1', 3, '1.000'], ['0.05', 0, '0'], ['0.5', 0, '1'],
]);

test('results match bcmath on random numbers', function () {
    mt_srand(9);
    $random = function () {
        $digits = fn (int $n) => implode('', array_map(fn () => mt_rand(0, 9), range(1, $n)));
        $scale = mt_rand(0, 12);

        return (mt_rand(0, 1) ? '-' : '').ltrim($digits(mt_rand(1, 30)), '0').mt_rand(1, 9).($scale ? '.'.$digits($scale) : '');
    };
    for ($i = 0; $i < 3000; $i++) {
        [$a, $b] = [$random(), $random()];
        expect(Decimal::of($a)->plus($b)->toFixed(24))->toBe(bcadd($a, $b, 24))
            ->and(Decimal::of($a)->minus($b)->equals(bcsub($a, $b, 24)))->toBeTrue()
            ->and(Decimal::of($a)->times($b)->toFixed(24))->toBe(bcmul($a, $b, 24))
            ->and(Decimal::of($a)->compareTo($b))->toBe(bccomp($a, $b, 24));
        // bcdiv truncates, so the exact quotient lies within one unit
        $difference = Decimal::of($a)->dividedBy($b, 9)->minus(bcdiv($a, $b, 9))->absolute();
        expect($difference->isGreaterThan('0.000000001'))->toBeFalse();
    }
})->skip(! extension_loaded('bcmath'), 'bcmath is not installed');
