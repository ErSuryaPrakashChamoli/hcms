<?php

/*
 * The rule packs are loaded on production (MariaDB) by `humiq:compliance:sync` during deploy.sh's seeding. SQLite, which
 * the feature tests use, does not enforce column lengths, so a field longer than its column passed every test and failed
 * only on MariaDB ("Data too long for column 'source'", found by the staging rehearsal of 2026-12-16 for EPF v4 and
 * TDS v5). Every pack field must fit the column it is written to (limits as in the migrations).
 */

const RULE_LIMITS = ['code' => 32, 'state' => 4, 'authority' => 32, 'name' => 255, 'source' => 255, 'status' => 32];
const EVIDENCE_LIMITS = ['authority' => 32, 'source_url' => 500, 'source_title' => 255, 'evidence_reference' => 255, 'evidence_checksum' => 64];
const DOCUMENT_LIMITS = ['source_url' => 500, 'sha256' => 64];
const NOTICE_LIMITS = ['jurisdiction' => 4, 'code' => 32, 'state' => 4, 'title' => 255];
// Stored as compliance-evidence/{rule id}/{sha256}-{file name} in a 255-character column (RuleVerifications::attachEvidence).
const EVIDENCE_FILE_NAME_LIMIT = 160;

/** @return list<string> */
function overLimits(array $values, array $limits, string $where): array
{
    $problems = [];
    foreach ($limits as $field => $limit) {
        if (isset($values[$field]) && is_string($values[$field]) && mb_strlen($values[$field]) > $limit) {
            $problems[] = "{$where} {$field}: ".mb_strlen($values[$field])." characters, the column holds {$limit}";
        }
    }

    return $problems;
}

it('keeps every rule pack field within the column it is written to', function () {
    $problems = [];
    foreach (glob(database_path('data/compliance/*.php')) ?: [] as $file) {
        foreach (require $file as $rule) {
            $where = basename($file).' '.$rule['code'].' '.($rule['state'] ?? '').' v'.$rule['version'];
            $problems = [...$problems, ...overLimits($rule, RULE_LIMITS, $where)];
            $problems = [...$problems, ...overLimits($rule['evidence'] ?? [], EVIDENCE_LIMITS, "{$where} evidence")];
            foreach (array_keys($rule['evidence']['mapping'] ?? []) as $parameter) {
                if (mb_strlen((string) $parameter) > 128) {
                    $problems[] = "{$where} mapping parameter {$parameter}: longer than 128";
                }
            }
            foreach ($rule['evidence_documents'] ?? [] as $document) {
                $problems = [...$problems, ...overLimits($document, DOCUMENT_LIMITS, "{$where} document")];
                if (mb_strlen(basename((string) $document['path'])) > EVIDENCE_FILE_NAME_LIMIT) {
                    $problems[] = "{$where} document {$document['path']}: file name longer than ".EVIDENCE_FILE_NAME_LIMIT;
                }
            }
        }
    }

    expect($problems)->toBe([]);
});

it('keeps every regulatory notice field within its column', function () {
    $problems = [];
    foreach (glob(database_path('data/compliance/notices/*.php')) ?: [] as $file) {
        foreach (require $file as $notice) {
            $problems = [...$problems, ...overLimits($notice, NOTICE_LIMITS, basename($file).' '.($notice['title'] ?? ''))];
        }
    }

    expect($problems)->toBe([]);
});
