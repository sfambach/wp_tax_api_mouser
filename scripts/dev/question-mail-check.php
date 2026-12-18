<?php declare(strict_types=1);

/**
 * F32 (Stefan 17.12.2026 «Rückfrage von Mouser … mit 'nem Ausrufezeichen bei 'ner Bestellung»), against real WordPress: the
 * module's registered mail reader takes Mouser customer service's mail («Mouser PL 283436867 PO 1417385 …») as a question
 * («other») of order 283436867; filed in the inbox it is that order's open question (filter taxmod_inbox_questions, which the
 * Lager shows as «!»), discarded it is gone.
 *
 *     php scripts/dev/question-mail-check.php [path/to/wordpress]
 *
 * Needs the Taxonomy Modeller and this module active (WP_ROOT, TAXMOD_ROOT override the paths); the no-write bracket rolls back.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';

use Taxmod\Core\Import\IncomingProposal;
use Taxmod\Core\Import\InboxStatus;
use Taxmod\Core\Import\Mail\MimeParser;
use Taxmod\WordPress\Import\InboxSchema;
use Taxmod\WordPress\Import\InboxTable;
use TaxApiMouser\Core\MouserMailParser;

wp_set_current_user(1);
InboxSchema::upgrade();

$failed = 0;
$check  = static function (bool $ok, string $what) use (&$failed): void {
    printf("  %s %s\n", $ok ? 'ok  ' : 'FAIL', $what);
    $failed += $ok ? 0 : 1;
};

$readers = array_values(array_filter((array) apply_filters('taxmail_parsers', []), static fn (mixed $p): bool => $p instanceof MouserMailParser));
$check(count($readers) === 1, 'the module registers its Mouser mail reader in WordPress');
$reader = $readers[0] ?? new MouserMailParser('check');
$mail   = (new MimeParser())->parse(1, (string) file_get_contents(dirname(__DIR__, 2) . '/tests/Core/fixtures/m2.eml'));
$check($reader->recognises($mail), 'it recognises the customer-service mail as Mouser\'s');
$proposal = $reader->parse($mail);
$check($proposal->orderNumber === '283436867' && $proposal->kind->value === 'other' && $proposal->lines === [], 'the mail is a question («other») of order 283436867, without items (' . $proposal->orderNumber . ', ' . $proposal->kind->value . ')');

$table = new InboxTable();
$id    = $table->add('mail', new IncomingProposal($proposal, []), '2026-12-16 14:43:53');
$asked = (array) apply_filters('taxmod_inbox_questions', [], []);
$check(in_array($id, array_column($asked['283436867'] ?? [], 'id'), true) && ($asked['283436867'][0]['platform'] ?? '') === 'Mouser', 'filed in the inbox it is the open question of order 283436867, named «Mouser»');
$table->close($id, InboxStatus::Discarded);
$check(! in_array($id, array_column(((array) apply_filters('taxmod_inbox_questions', [], []))['283436867'] ?? [], 'id'), true), 'discarded in the inbox, the order has no question any more');

echo $failed === 0 ? "question-mail-check: all green\n" : "question-mail-check: {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
