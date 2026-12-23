<?php

declare(strict_types=1);

use LearningMcp\Compliance\ComplianceScanner;
use LearningMcp\Compliance\ComplianceStore;
use LearningMcp\Compliance\RulesetLoader;

require_once dirname(__DIR__) . '/src/host-bootstrap.php';

$failed = false;
$check = static function (bool $passed, string $label) use (&$failed): void {
    fwrite($passed ? STDOUT : STDERR, sprintf("[%s] %s\n", $passed ? 'PASS' : 'FAIL', $label));
    $failed = $failed || !$passed;
};

$temporary = sys_get_temp_dir() . '/weline-compliance-' . bin2hex(random_bytes(5));
mkdir($temporary, 0700, true);

try {
    $loader = new RulesetLoader(dirname(__DIR__) . '/compliance/rulesets');
    $rulesets = $loader->loadDirectory();
    $check(count($rulesets) === 3, 'three bundled rulesets load');
    $ids = array_column($rulesets, 'id');
    sort($ids);
    $check($ids === ['cn-consumables', 'eu-consumables', 'us-consumables'], 'bundled ruleset ids are stable');
    $check(count($rulesets[0]['requirements']) >= 8, 'rulesets carry requirements');

    $invalid = $rulesets[0];
    $invalid['requirements'][] = ['id' => 'DUP', 'kind' => 'required_field', 'severity' => 'high'];
    $invalid['requirements'][] = ['id' => 'DUP', 'kind' => 'required_field', 'severity' => 'high'];
    $threw = false;
    try {
        RulesetLoader::validate($invalid);
    } catch (RuntimeException) {
        $threw = true;
    }
    $check($threw, 'duplicate requirement ids are rejected');

    $store = new ComplianceStore($temporary . '/compliance.db');
    foreach ($rulesets as $ruleset) {
        $store->upsertRuleset($ruleset);
    }
    $check(count($store->rulesets()) === 3, 'store lists latest rulesets');

    $versioned = $rulesets[1];
    $versioned['version'] = 2;
    $versioned['requirements'][0]['severity'] = 'low';
    $store->upsertRuleset(RulesetLoader::validate($versioned, 'versioned'));
    $check((int) $store->ruleset($versioned['id'])['version'] === 2, 'store keeps the latest ruleset version');
    $check((int) $store->ruleset($versioned['id'], 1)['version'] === 1, 'store keeps older versions addressable');

    $products = json_decode((string) file_get_contents(dirname(__DIR__) . '/compliance/fixtures/products.json'), true);
    $scanner = new ComplianceScanner($store);

    $eu = $scanner->scan($products, ['eu-consumables'], 'project:demo', 'tester');
    $euRules = array_column($eu['findings'], 'rule_id');
    foreach ([
        'EU-GPSR-MANUFACTURER-ADDRESS',
        'EU-GPSR-RESPONSIBLE-NAME',
        'EU-REACH-SDS',
        'EU-ROHS-LEAD',
        'EU-DOC',
        'EU-EPR-REGISTRATION',
        'EU-CLAIM-SAFE',
    ] as $expected) {
        $check(in_array($expected, $euRules, true), 'EU scan finds ' . $expected);
    }
    $check(!in_array('EU-ROHS-MERCURY', $euRules, true), 'EU scan does not flag substances under the limit');
    $check(($eu['summary']['by_severity']['critical'] ?? 0) === 1, 'EU summary counts the critical lead finding');
    $check(!in_array('CLEAN-003', array_column($eu['findings'], 'product_ref'), true), 'clean product produces no EU findings');

    $us = $scanner->scan($products, ['us-consumables'], 'project:demo', 'tester');
    $usRules = array_column($us['findings'], 'rule_id');
    $check(in_array('US-UN383', $usRules, true), 'US scan finds the battery transport gap');
    $check(in_array('US-PROP65-WARNING', $usRules, true), 'US scan finds the Prop 65 gap');
    $check(!in_array('US-FCC-SDOC', $usRules, true), 'conditional FCC rule does not fire without electronics');

    $cn = $scanner->scan($products, ['cn-consumables'], 'project:demo', 'tester');
    $check(count($cn['findings']) >= 5, 'CN scan finds missing label fields');

    $finding = $eu['findings'][0];
    $store->waive((string) $finding['id'], '供应商已提交整改计划', 'compliance-owner', '2027-01-31');
    $waived = $store->finding((string) $finding['id']);
    $check($waived['status'] === 'waived' && is_array($waived['waiver']), 'waiver updates the finding and is stored');
    $check(count($store->auditTail(10)) >= 2, 'compliance audit records scans and waivers');
    $check($store->latestScan() !== null, 'latest scan is queryable');

    $other = new ComplianceStore($temporary . '/other.db');
    $check($other->findings() === [], 'a separate project database starts empty');
} finally {
    if (is_dir($temporary)) {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($temporary, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($temporary);
    }
}

exit($failed ? 1 : 0);
