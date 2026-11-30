const { spawnSync } = require('node:child_process');
const path = require('node:path');

const suites = {
  paanyaya: 'test_paanyaya_e2e.php',
  scheduling: 'test_scheduling_fixes.php',
  cfa: 'test_cfa_and_arbitration_workflows_e2e.php',
  lupon: 'test_lupon_dashboard.php',
  conciliation: 'test_conciliation_transition_and_timeline_e2e.php',
  show_cause: 'test_show_cause_workflow_matrix.php',
  regressions: 'test_cfa_and_service_verification_regressions.php',
  resident_google: 'test_resident_google_registration.php',
  quick_grievance: 'test_quick_grievance_workflow.php',
  settings_permissions: 'test_settings_admin_permissions.php',
  new_features: 'test_new_features.php',
  workflow_bugs: 'test_workflow_bug_regressions.php',
  revision_a1_a10: 'test_revision_a1_a10.php',
  routing_eval: 'evaluate_routing_classifier.php'
};

const requested = process.argv.slice(2);
const selected = requested.length ? requested : Object.keys(suites);
const unknown = selected.filter((name) => !Object.hasOwn(suites, name));
if (unknown.length) {
  console.error('Unknown test suite:', unknown.join(', '));
  process.exit(1);
}

if (!process.env.DB_NAME) {
  console.error('Set DB_NAME and the connection settings for an isolated local AGAP test database.');
  process.exit(1);
}
const dbHost = process.env.DB_HOST || '127.0.0.1';
if (!['127.0.0.1', 'localhost'].includes(dbHost)) {
  console.error('AGAP integration tests require a local MySQL test database.');
  process.exit(1);
}

const php = process.env.PHP_BINARY || 'php';
const options = {
  cwd: path.resolve(__dirname, '..'),
  env: { ...process.env, DB_HOST: dbHost },
  encoding: 'utf8'
};
const preflight = spawnSync(php, ['-r', [
  'if (!extension_loaded("mbstring") || !extension_loaded("pdo_mysql")) {',
  '    fwrite(STDERR, "Tests require the PHP mbstring and pdo_mysql extensions." . PHP_EOL); exit(1);',
  '}',
  'require "backend/config/database.php";',
  '$db = (new Database())->connect();',
  '$selectedDb = (string) $db->query("SELECT DATABASE()")->fetchColumn();',
  '$expectedDb = (string) getenv("DB_NAME");',
  'if ($selectedDb !== $expectedDb) {',
  '    fwrite(STDERR, "Selected database mismatch: expected {$expectedDb}, got {$selectedDb}." . PHP_EOL); exit(1);',
  '}',
  '$db->query("SELECT invitation_number FROM paanyaya_preparations LIMIT 0");',
  '$db->query("SELECT parent_paanyaya_id FROM paanyayas LIMIT 0");',
  '$db->query("SELECT settlement_status FROM settlements LIMIT 0");',
  '$db->query("SELECT award_status FROM arbitration_records LIMIT 0");',
  '$db->query("SELECT source_document_id FROM case_transmittals LIMIT 0");',
  '$db->query("SELECT arbitration_id FROM execution_proceedings LIMIT 0");',
  '$db->query("SELECT google_subject FROM users LIMIT 0");',
  '$db->query("SELECT deleted_at, assigned_queue, routing_rule_version FROM complaints LIMIT 0");',
  '$db->query("SELECT entry_hash, prev_hash FROM audit_trails LIMIT 0");',
  '$db->query("SELECT 1 FROM anonymous_concerns LIMIT 0");',
  '$db->query("SELECT 1 FROM closure_requests LIMIT 0");',
  'echo "AGAP test database ready (" . $selectedDb . ")";'
].join('\n')], options);
if (preflight.error || preflight.status !== 0 || !preflight.stdout.trim().startsWith('AGAP test database ready')) {
  console.error('Unable to start AGAP tests:', preflight.error?.message || preflight.stderr || preflight.stdout);
  process.exit(1);
}

let failed = 0;
for (const name of selected) {
  const file = path.join('backend', 'tests', suites[name]);
  console.log('\nRunning ' + name + ' (' + file + ')');
  const result = spawnSync(php, [file], { ...options, stdio: 'inherit' });
  if (result.status !== 0) {
    failed++;
    if (result.error) console.error(result.error.message);
    if (result.signal) console.error('Terminated by', result.signal);
  }
}
console.log('\n' + (selected.length - failed) + ' passed, ' + failed + ' failed');
process.exitCode = failed ? 1 : 0;
