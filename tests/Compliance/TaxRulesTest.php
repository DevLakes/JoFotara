<?php

use JBadarneh\JoFotara\Compliance\Support\Actor;
use JBadarneh\JoFotara\Tests\Compliance\Lab;

$author = fn () => Lab::actor(Actor::ROLE_TAX_AUTHOR);
$approver = fn () => Lab::actor(Actor::ROLE_TAX_APPROVER);

test('a new version leaves the old one in place', function () use ($author) {
    $lab = new Lab(withRules: false);
    $rules = $lab->engine->taxRules;
    $rules->create($author(), Lab::rule());
    $rules->create($author(), Lab::rule(['rate' => '10']));

    expect(array_map(fn ($rule) => [$rule->version, (string) $rule->rate(), $rule->status], $rules->all('T-STANDARD')))->toBe([[1, '16', 'draft'], [2, '10', 'draft']])
        ->and(array_column($lab->engine->outbox->events(), 'type'))->toBe(['TaxRuleVersionCreated', 'TaxRuleVersionCreated']);
});

test('a future version is approved ahead and applies from its date; issued invoices keep theirs', function () {
    $lab = new Lab;
    $before = $lab->issue(Lab::invoice());
    $lab->approve(Lab::rule(['rate' => '10', 'effective_from' => '2026-07-01']));

    $sameDay = $lab->issue(Lab::invoice(['number' => 'INV-2']));
    $lab->now = '2026-07-01 09:00:00';
    $after = $lab->issue(Lab::invoice(['number' => 'INV-3']));

    $used = fn (array $document) => [$lab->content($document)['lines'][0]['tax_rule']['version'], $lab->content($document)['commercial']['tax']];
    expect($used($before))->toBe([1, '16.000'])
        ->and($used($sameDay))->toBe([1, '16.000'])
        ->and($used($after))->toBe([2, '10.000'])
        ->and($lab->discrepancies())->toBe([])
        ->and(array_map(fn ($rule) => $rule->statusOn('2026-06-15'), $lab->engine->taxRules->all('T-STANDARD')))->toBe(['active', 'approved']);
});

test('the rule in force on the tax date is used, not the one of the issue date', function () {
    $lab = new Lab;
    $lab->approve(Lab::rule(['rate' => '10', 'effective_from' => '2026-06-12']));
    $content = $lab->content($lab->issue(Lab::invoice(['payment_received_on' => '2026-06-11'])));

    expect($content['commercial']['tax'])->toBe('16.000');
});

test('rules that are not approved, expired or archived cannot be used', function () use ($author, $approver) {
    $lab = new Lab(withRules: false);
    $rules = $lab->engine->taxRules;
    $attempt = fn (string $number) => issueCodes(fn () => $lab->issue(Lab::invoice(['number' => $number])));

    expect($attempt('A'))->toBe(['tax_classification_missing']);
    $rules->create($author(), Lab::rule());
    expect($attempt('B'))->toBe(['tax_classification_missing']);
    $rules->submitForReview($author(), 'T-STANDARD', 1);
    expect($attempt('C'))->toBe(['tax_classification_missing']);
    $rules->approve($approver(), 'T-STANDARD', 1, 'ok');
    expect($attempt('D'))->toBe([]);
    $rules->archive($approver(), 'T-STANDARD', 1);
    expect($attempt('E'))->toBe(['tax_classification_missing']);

    $lab->approve(Lab::rule(['rule_id' => 'T-OLD', 'effective_to' => '2026-06-14']));
    expect($attempt('F'))->toBe(['tax_classification_missing'])
        ->and($rules->get('T-OLD', 1)->statusOn('2026-06-15'))->toBe('expired');
});

test('approval needs a second person, a note and the right role', function () use ($author, $approver) {
    $lab = new Lab(withRules: false);
    $rules = $lab->engine->taxRules;
    $both = new Actor('both', [Actor::ROLE_TAX_AUTHOR, Actor::ROLE_TAX_APPROVER]);
    $rules->create($both, Lab::rule());

    expect(refusal(fn () => $rules->approve($approver(), 'T-STANDARD', 1, 'ok')))->toBe('tax_rule_status_invalid');
    $rules->submitForReview($both, 'T-STANDARD', 1);
    expect(refusal(fn () => $rules->approve($both, 'T-STANDARD', 1, 'ok')))->toBe('tax_rule_self_approval')
        ->and(refusal(fn () => $rules->approve($author(), 'T-STANDARD', 1, 'ok')))->toBe('forbidden')
        ->and(refusal(fn () => $rules->approve($approver(), 'T-STANDARD', 1, ' ')))->toBe('tax_rule_note_missing')
        ->and(refusal(fn () => $rules->create(Lab::actor(Actor::ROLE_ISSUER), Lab::rule())))->toBe('forbidden')
        ->and(refusal(fn () => new Actor('x', [Actor::ROLE_ISSUER, Actor::ROLE_TAX_APPROVER])))->toBe('roles_conflict');
});

test('a stored version cannot be changed or deleted, even with SQL', function (string $sql) {
    $lab = new Lab;
    expect(fn () => $lab->pdo->exec($sql))->toThrow(PDOException::class);
})->with([
    "UPDATE jofotara_tax_rule_versions SET definition = '{}'",
    "UPDATE jofotara_tax_rule_versions SET effective_to = '2020-01-02'",
    "UPDATE jofotara_tax_rule_versions SET approved_by = 'someone'",
    "UPDATE jofotara_tax_rule_versions SET status = 'draft'",
    'DELETE FROM jofotara_tax_rule_versions',
]);

test('invalid definitions are refused', function (array $changes) use ($author) {
    expect(refusal(fn () => (new Lab(withRules: false))->engine->taxRules->create($author(), $changes + Lab::rule())))->toBe('tax_rule_invalid');
})->with([
    'foreign jurisdiction' => [['jurisdiction' => 'SA']],
    'rate JoFotara does not know' => [['rate' => '15']],
    'zero-rated with a rate' => [['category' => 'zero_rated', 'rate' => '16']],
    'unknown category' => [['category' => 'vat']],
    'float rate' => [['rate' => 16.0]],
    'no legal reference' => [['legal_reference' => '']],
    'no effective date' => [['effective_from' => null]],
    'end before start' => [['effective_to' => '2019-01-01']],
]);

test('a foreign customer is never classified automatically', function () {
    $lab = new Lab;
    $foreign = fn (array $line, string $number) => Lab::invoice(['number' => $number, 'customer' => Lab::foreignCustomer()], $line);

    expect(issueCodes(fn () => $lab->issue($foreign(['delivery_country' => 'QA'], 'A'))))->toBe(['tax_classification_review'])
        ->and(issueCodes(fn () => $lab->issue($foreign(['delivery_country' => 'QA', 'tax_classification' => ['rule_id' => 'T-EXPORT']], 'B'))))->toBe(['tax_classification_reason_missing'])
        // A qualifying export, and a foreign customer whose service is used in Jordan
        ->and($lab->content($lab->issue($foreign(['delivery_country' => 'QA', 'tax_classification' => ['rule_id' => 'T-EXPORT', 'reason' => 'Contract 7, used in Qatar']], 'C')))['commercial']['tax'])->toBe('0.000')
        ->and(issueCodes(fn () => $lab->issue($foreign(['delivery_country' => 'JO', 'tax_classification' => ['rule_id' => 'T-EXPORT', 'reason' => 'x']], 'D'))))->toBe(['tax_rule_not_applicable'])
        ->and($lab->content($lab->issue($foreign(['delivery_country' => 'JO', 'tax_classification' => ['rule_id' => 'T-FOREIGN-LOCAL', 'reason' => 'Used in Jordan']], 'E')))['commercial']['tax'])->toBe('16.000');
});

test('two rules that fit are left to a person', function () {
    $lab = new Lab;
    $lab->approve(Lab::rule(['rule_id' => 'T-OTHER', 'rate' => '10']));
    expect(issueCodes(fn () => $lab->issue(Lab::invoice())))->toBe(['tax_classification_review']);
});

test('export and local lines do not mix in one invoice, and out-of-scope supplies have no JoFotara category', function () {
    $lab = new Lab;
    $lines = [['delivery_country' => 'QA', 'tax_classification' => ['rule_id' => 'T-EXPORT', 'reason' => 'a']], ['tax_classification' => ['rule_id' => 'T-FOREIGN-LOCAL', 'reason' => 'b']]];

    expect(issueCodes(fn () => $lab->issue(Lab::invoice(['customer' => Lab::foreignCustomer()], ...$lines))))->toBe(['transaction_types_mixed'])
        ->and(issueCodes(fn () => $lab->issue(Lab::invoice(['number' => 'B'], ['service_category' => 'outside']))))->toBe(['jofotara_category_missing']);
});

test('rules move between installations as JSON, without their approval', function () use ($author) {
    $source = new Lab;
    $json = $source->engine->taxRules->export($author());
    $copies = (new Lab(withRules: false))->engine->taxRules->import($author(), $json);

    expect($copies)->toHaveCount(6)
        ->and(array_unique(array_map(fn ($rule) => $rule->status, $copies)))->toBe(['draft'])
        ->and($copies[0]->definition)->toBe($source->engine->taxRules->all()[0]->definition);
});

test('the shipped rules are Jordanian drafts that need a date, a source and legal verification', function () use ($author) {
    $json = file_get_contents(__DIR__.'/../../resources/jordan-tax-rules.json');
    $rules = json_decode($json, true)['rules'];
    $lab = new Lab(withRules: false);

    expect(refusal(fn () => $lab->engine->taxRules->import($author(), $json)))->toBe('tax_rule_invalid')
        ->and($lab->engine->taxRules->all())->toBe([]);

    $imported = $lab->engine->taxRules->import($author(), $json, array_fill_keys(array_column($rules, 'rule_id'), '2026-01-01'));
    foreach ($imported as $rule) {
        expect($rule->status)->toBe('draft')
            ->and($rule->definition['needs_legal_verification'])->toBeTrue()
            ->and($rule->definition['jurisdiction'])->toBe('JO')
            ->and($rule->definition['open_questions'])->not->toBe([]);
    }
});
