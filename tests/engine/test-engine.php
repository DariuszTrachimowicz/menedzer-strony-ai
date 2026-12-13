<?php
// Uruchom: php -d zend.assertions=1 tests/engine/test-engine.php
// Silnik bez WordPressa: cofnięcie ze stanu failed, uzgodnienie starego executing, brak podwójnego zapisu.
declare(strict_types=1);

if (ini_get('zend.assertions') !== '1') { fwrite(STDERR, "Uruchom z -d zend.assertions=1.\n"); exit(1); }
$src = dirname(__DIR__, 2) . '/src/Operations/';
foreach (array('OperationFailure', 'Operation', 'OperationRegistry', 'LockManager', 'OperationEngine') as $class) { require $src . $class . '.php'; }

use ASM\Operations\Operation;
use ASM\Operations\OperationEngine;
use ASM\Operations\OperationFailure;
use ASM\Operations\OperationRegistry;
use ASM\Operations\LockManager;

// Magazyn w pamięci: operacja przechodzi przez tablicę jak przez JSON w bazie.
final class MemoryStore
{
    public array $rows = array();
    public array $keys = array();
    public function save(Operation $o): void { $this->rows[$o->id()] = $o->toArray(); }
    public function saveIfStatus(Operation $o, string $expected): bool
    {
        if (($this->rows[$o->id()]['status'] ?? null) !== $expected) { return false; }
        $this->save($o);
        return true;
    }
    public function get(string $id): ?Operation { return isset($this->rows[$id]) ? Operation::fromArray($this->rows[$id]) : null; }
    public function operationIdForKey(string $key): ?string { return $this->keys[$key] ?? null; }
    public function bindKey(string $key, string $id): bool { $this->keys[$key] ??= $id; return $this->keys[$key] === $id; }
}

final class FakeResource
{
    public array $state = array('a' => 'stare');
    public int $applied = 0;
    /** @var bool|null|\Throwable */
    public $verify = true;
    public bool $snapshotFails = false;
    public bool $applyFails = false;
    public bool $refuses = false;
    public function wrote(): bool { return $this->applied > 0; }

    public function snapshot(array $target): array
    {
        if ($this->snapshotFails) { throw new \RuntimeException('dysk'); }
        $id = (string) ($target['id'] ?? '');
        return array('exists' => isset($this->state[$id]), 'value' => $this->state[$id] ?? null);
    }
    public function apply(array $target, array $change): void
    {
        if ($this->refuses) { throw new OperationFailure('asm_fake_refused', 'Odmowa przed zapisem.'); }
        $this->applied++;
        $this->state[(string) ($target['id'] ?? '')] = $change['value'];
        if ($this->applyFails) { throw new OperationFailure('asm_fake_partial', 'Zapis częściowy.'); }
    }
    public function verify(array $target, array $change): ?bool
    {
        if ($this->verify instanceof \Throwable) { throw $this->verify; }
        return $this->verify;
    }
    public function rollback(array $target, array $snapshot): void { $this->state[(string) $target['id']] = $snapshot['value']; }
}

function fails(callable $f, string $code): void
{
    try { $f(); } catch (OperationFailure $e) { assert($e->operationCode() === $code, $e->operationCode() . ' zamiast ' . $code); return; }
    assert(false, "brak błędu $code");
}

$locks = new class {
    public array $held = array();
    public array $seen = array();
    public function acquire(string $key, string $owner, int $until): bool
    {
        $this->seen[] = $key;
        if (isset($this->held[$key])) { return false; }
        $this->held[$key] = $owner;
        return true;
    }
    public function release(string $key, string $owner): bool { unset($this->held[$key]); return true; }
};
$store = new MemoryStore();
$res = new FakeResource();
$registry = new OperationRegistry();
foreach (array('option.update', 'cron.schedule', 'file.move', 'content.create') as $action) { $registry->register($action, $res); }
$engine = new OperationEngine($registry, $store, new LockManager($locks));
$req = static fn(string $action = 'option.update', $value = 'nowe', array $target = array('type' => 'options', 'id' => 'a')): array
    => array('action' => $action, 'target' => $target, 'change' => array('value' => $value));
$reset = static function () use ($res): void { $res->state = array('a' => 'stare'); $res->verify = true; $res->applyFails = false; $res->refuses = false; $res->snapshotFails = false; $res->applied = 0; };

foreach (array(true, false) as $guarded) {
    $mode = $guarded ? 'MCP' : 'REST';

    // 1. Zapis wykonany, weryfikacja fałszywa: failed, ale cofnięcie przywraca stan sprzed zmiany.
    $reset(); $res->verify = false;
    $op = $engine->execute($engine->preview($req(), 1, $guarded)->id(), "k1-$mode");
    assert($op->status() === 'failed' && $op->errorCode() === 'asm_verification_failed' && $res->state['a'] === 'nowe', $mode);
    assert($op->afterHash() !== null && $engine->rollbackAvailable($op), "$mode: failed po zapisie ma stan po");
    assert($engine->rollback($op->id())->status() === 'rolled_back' && $res->state['a'] === 'stare', "$mode: cofnięcie z failed");
    fails(fn() => $engine->rollback($op->id()), 'asm_rollback_unavailable');

    // Odmowa przed zapisem: stan zmienił ktoś inny, cofnięcie go nie rusza.
    $reset(); $res->refuses = true;
    $op = $engine->execute($engine->preview($req(), 1, $guarded)->id(), "k1b-$mode");
    $res->state['a'] = 'cudza zmiana';
    assert($op->status() === 'failed' && $op->afterHash() === null && ! $engine->rollbackAvailable($op), "$mode: odmowa bez cofnięcia");

    // 2. verify rzuca wyjątek, apply rzuca po częściowym zapisie: też da się cofnąć.
    foreach (array('verify', 'apply') as $where) {
        $reset();
        if ($where === 'verify') { $res->verify = new \RuntimeException('x'); } else { $res->applyFails = true; }
        $op = $engine->execute($engine->preview($req(), 1, $guarded)->id(), "k2-$mode-$where");
        assert($op->status() === 'failed' && $res->state['a'] === 'nowe' && $engine->rollbackAvailable($op), "$mode $where");
        assert($engine->rollback($op->id())->status() === 'rolled_back' && $res->state['a'] === 'stare', "$mode $where: cofnięcie");
    }

    // 3. Stan zmienił się po operacji (failed albo verified): cofnięcie odmawia i zostawia późniejszą zmianę.
    foreach (array(false, true) as $verify) {
        $reset(); $res->verify = $verify;
        $op = $engine->execute($engine->preview($req(), 1, $guarded)->id(), "k3-$mode-" . (int) $verify);
        $res->state['a'] = 'zmiana człowieka';
        fails(fn() => $engine->rollback($op->id()), 'asm_conflict');
        assert($res->state['a'] === 'zmiana człowieka' && $engine->get($op->id())->status() === ($verify ? 'verified' : 'failed'), $mode);
    }

    // 4. Zasób bez pomiaru (cron, file.move): cofnięcie niedostępne w każdym stanie, kopia nie jest przywracana.
    foreach (array('cron.schedule', 'file.move') as $action) {
        foreach (array(true, false) as $verify) {
            $reset(); $res->verify = $verify;
            $op = $engine->execute($engine->preview($req($action), 1, $guarded)->id(), "k4-$mode-$action-" . (int) $verify);
            assert(! $engine->rollbackAvailable($op), "$mode $action");
            fails(fn() => $engine->rollback($op->id()), 'asm_rollback_unavailable');
            assert($res->state['a'] === 'nowe', "$mode $action: stan nietknięty");
        }
    }

    // 5. Operacja zatrzymana na blokadzie niczego nie zapisała: nie ma czego cofać.
    $reset();
    $op = $engine->preview($req(), 1, $guarded);
    $locks->held['options:a'] = 'ktoś inny';
    $op = $engine->execute($op->id(), "k5-$mode");
    unset($locks->held['options:a']);
    assert($op->status() === 'failed' && $op->errorCode() === 'asm_resource_locked' && $res->applied === 0 && ! $engine->rollbackAvailable($op), $mode);
    fails(fn() => $engine->rollback($op->id()), 'asm_rollback_unavailable');

    // 6. Brak podwójnego zapisu: ten sam klucz, inny klucz, uzgadnianie.
    $reset();
    $op = $engine->preview($req(), 1, $guarded);
    $engine->execute($op->id(), "k6-$mode");
    $engine->execute($op->id(), "k6-$mode");
    $engine->execute($op->id(), "k6-$mode-inny");
    $engine->reconcile($op->id());
    assert($res->applied === 1 && $engine->get($op->id())->status() === 'verified', "$mode: jeden zapis");

    // 7. Kopia stanu rzuciła błąd: operacja zostaje previewed, a ponowienie z tym samym kluczem wykonuje ją raz.
    $reset();
    $op = $engine->preview($req(), 1, $guarded);
    $res->snapshotFails = true;
    try { $engine->execute($op->id(), "k7-$mode"); assert(false); } catch (\RuntimeException $e) {}
    assert($engine->get($op->id())->status() === 'previewed' && $res->applied === 0 && $locks->held === array(), $mode);
    $res->snapshotFails = false;
    assert($engine->execute($op->id(), "k7-$mode")->status() === 'verified' && $res->applied === 1, "$mode: ponowienie po błędzie kopii");
    assert($engine->execute($op->id(), "k7-$mode")->status() === 'verified' && $res->applied === 1, $mode);

    // 8. Stare executing (proces zginął): uzgodnienie przez verify, bez ponownego apply.
    foreach (array(array(true, 'verified', null), array(false, 'failed', 'asm_execution_interrupted'), array(null, 'unknown', 'asm_execution_interrupted')) as [$verify, $status, $code]) {
        $reset();
        $op = $engine->preview($req(), 1, $guarded);
        $row = $store->rows[$op->id()];
        $row['status'] = 'executing';
        $row['status_at'] = time() - 5;
        $store->rows[$op->id()] = $row;
        $res->verify = $verify;
        assert($engine->reconcile($op->id())->status() === 'executing', "$mode: świeże executing zostaje");
        // Wiersz sprzed tej wersji nie ma status_at: też jest stary.
        if ($verify === true) { unset($store->rows[$op->id()]['status_at']); } else { $store->rows[$op->id()]['status_at'] = time() - OperationEngine::STALE_EXECUTING_SECONDS; }
        $done = $engine->reconcile($op->id());
        assert($done->status() === $status && $done->errorCode() === $code && $res->applied === 0, "$mode: executing -> $status");
        assert($engine->get($op->id())->status() === $status && $engine->execute($op->id(), "k8-$mode-$status")->status() === $status && $res->applied === 0, $mode);
        // Stan „po” nie był zmierzony przy zapisie, więc cofnięcia nie ma.
        assert(! $engine->rollbackAvailable($done), $mode);
    }

    // 9. Proces uznany za martwy skończył w trakcie uzgadniania: zostaje jego wynik.
    $reset();
    $op = $engine->preview($req(), 1, $guarded);
    $store->rows[$op->id()]['status'] = 'executing';
    $store->rows[$op->id()]['status_at'] = 1;
    $res->verify = null;
    // verify zwraca null (unknown), ale tuż przed zapisem wiersz zmienia właściciel: symulacja przez podmianę magazynu.
    $racing = new class($store) {
        public function __construct(private MemoryStore $s) {}
        public function save(Operation $o): void { $this->s->save($o); }
        public function saveIfStatus(Operation $o, string $expected): bool { $this->s->rows[$o->id()]['status'] = 'verified'; return $this->s->saveIfStatus($o, $expected); }
        public function get(string $id): ?Operation { return $this->s->get($id); }
        public function operationIdForKey(string $key): ?string { return $this->s->operationIdForKey($key); }
        public function bindKey(string $key, string $id): bool { return $this->s->bindKey($key, $id); }
    };
    assert((new OperationEngine($registry, $racing))->reconcile($op->id())->status() === 'verified', "$mode: wynik żywego procesu wygrywa");

    // 10. unknown po wykonaniu nadal uzgadnia się jak dotąd.
    $reset(); $res->verify = null;
    $op = $engine->execute($engine->preview($req(), 1, $guarded)->id(), "k10-$mode");
    assert($op->status() === 'unknown' && $engine->reconcile($op->id())->status() === 'unknown');
    $res->verify = true;
    assert($engine->reconcile($op->id())->status() === 'verified' && $res->applied === 1, $mode);
}

// 11. Dwa równoległe utworzenia nie dzielą blokady; ta sama operacja zawsze ma ten sam klucz.
$reset(); $locks->seen = array();
$first = $engine->preview($req('content.create', 'x', array('type' => 'things')), 1);
$second = $engine->preview($req('content.create', 'y', array('type' => 'things')), 1);
$engine->execute($first->id(), 'k11-a');
$engine->execute($second->id(), 'k11-b');
assert(count($locks->seen) === 2 && $locks->seen[0] !== $locks->seen[1]);

echo "PASS: cofnięcie z failed, strażnik w REST i MCP, uzgadnianie executing, jeden zapis, blokada tworzenia\n";
