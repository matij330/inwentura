<?php
declare(strict_types=1);
require __DIR__.'/../src/bootstrap.php';
// The old draft uses a catalog ID instead of a CSV product. Restart only this unfinished entry.
if (isset($_SESSION['draft']) && !isset($_SESSION['draft']['product'])) unset($_SESSION['draft']);
if (($_GET['api'] ?? '') === 'search') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        $inv = openInventory($db);
        $found = searchProducts($db,$inv['magazyn'],field($_GET,'q',255));
        echo json_encode(['results'=>array_slice($found,0,50),'more'=>count($found)>50], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    } catch (InvalidArgumentException $e) {
        http_response_code(400); echo json_encode(['error'=>$e->getMessage()]);
    } catch (Throwable $e) {
        error_log((string)$e); http_response_code(500); echo json_encode(['error'=>'Nie udało się wyszukać towaru.']);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!is_string($_POST['csrf'] ?? null) || !hash_equals($_SESSION['csrf'], $_POST['csrf'])) {
            throw new InvalidArgumentException('Sesja formularza wygasła. Odśwież stronę.');
        }
        $action = field($_POST, 'action', 30);
        switch ($action) {
            case 'create':
                $name = field($_POST, 'nazwa', 200);
                $warehouse = field($_POST, 'magazyn', 100);
                if (!rows($db,'SELECT id FROM import_stanow_csv WHERE magazyn=? LIMIT 1',[$warehouse])) throw new InvalidArgumentException('Wybierz magazyn z listy CSV.');
                $worker = field($_POST, 'pracownik', 100);
                $id = field($_POST, 'create_id', 36);
                if (!hash_equals($_SESSION['create_id'] ?? '', $id)) throw new InvalidArgumentException('Odśwież formularz nowego liczenia.');
                if (!rows($db, 'SELECT id FROM inwentaryzacje WHERE id = ?', [$id])) {
                    run($db, 'INSERT INTO inwentaryzacje (id,nazwa,magazyn) VALUES (?,?,?)', [$id,$name,$warehouse]);
                }
                $_SESSION['inventory'] = $id;
                $_SESSION['worker'] = $worker;
                unset($_SESSION['draft'], $_SESSION['create_id']);
                break;
            case 'choose':
                $id = field($_POST, 'inventory', 36);
                $worker = field($_POST, 'pracownik', 100);
                if (!rows($db, 'SELECT id FROM inwentaryzacje WHERE id = ?', [$id])) throw new InvalidArgumentException('Nie znaleziono liczenia.');
                $_SESSION['inventory'] = $id;
                $_SESSION['worker'] = $worker;
                unset($_SESSION['draft']);
                break;
            case 'leave':
                unset($_SESSION['inventory'], $_SESSION['draft']);
                break;
            case 'search':
                $inv = openInventory($db);
                $query = field($_POST,'q',255);
                $p = uniqueMatch(searchProducts($db,$inv['magazyn'],$query));
                if (!$p) {
                    unset($_SESSION['draft']);
                    header('Location: index.php?q='.rawurlencode($query), true, 303);
                    exit;
                }
                $_SESSION['draft'] = ['id'=>uuid(),'product'=>csvProduct($db,$inv['magazyn'],$p['kod']),'manual'=>false,'step'=>2];
                break;
            case 'select':
                $inv = openInventory($db);
                $p = csvProduct($db,$inv['magazyn'],field($_POST,'kod',100));
                $_SESSION['draft'] = ['id'=>uuid(),'product'=>$p,'manual'=>false,'step'=>2];
                break;
            case 'manual':
                $inv = openInventory($db);
                $p = manualProduct($_POST);
                // If the code is known in the selected warehouse, prefer its CSV metadata.
                $known = rows($db,'SELECT id FROM import_stanow_csv WHERE magazyn=? AND kod=? LIMIT 1',[$inv['magazyn'],$p['kod']]);
                if ($known) $p = csvProduct($db,$inv['magazyn'],$p['kod']);
                else {
                    // A code already in the shared catalog keeps its established identity.
                    $catalog = rows($db,'SELECT kod,ean,nazwa,jednostka FROM towary WHERE kod=?',[$p['kod']]);
                    if ($catalog) $p = $catalog[0];
                }
                $_SESSION['draft'] = ['id'=>uuid(),'product'=>$p,'manual'=>!$known,'step'=>2];
                break;
            case 'part':
                openInventory($db);
                if (($_SESSION['draft']['step'] ?? 0) !== 2) throw new InvalidArgumentException('Najpierw wskaż towar.');
                $partData = countingPart($_POST);
                $_SESSION['draft']['nr_partii'] = $partData['nr_partii'];
                $_SESSION['draft']['partia_tryb'] = $partData['bez_partii'] === 1 ? 'brak' : 'numer';
                $_SESSION['draft']['step'] = 3;
                break;
            case 'quantity':
                openInventory($db);
                if (($_SESSION['draft']['step'] ?? 0) !== 3) throw new InvalidArgumentException('Najpierw określ partię lub wybierz towar bez partii.');
                $unit = field($_POST, 'jednostka', 20);
                $qty = quantity(field($_POST, 'ilosc', 30));
                $_SESSION['draft']['ilosc'] = $qty;
                $_SESSION['draft']['jednostka'] = $unit;
                $_SESSION['draft']['step'] = 4;
                break;
            case 'back':
                $step = $_SESSION['draft']['step'] ?? 0;
                if ($step > 2) $_SESSION['draft']['step']--;
                else unset($_SESSION['draft']);
                break;
            case 'cancel':
                unset($_SESSION['draft']);
                break;
            case 'save':
                $id = field($_POST, 'entry_id', 36);
                $inv = inventory($db);
                // Powtórzony POST: identyczny identyfikator nie tworzy drugiego wpisu.
                $existing = rows($db, 'SELECT id FROM pozycje_liczenia WHERE id = ? AND inwentaryzacja_id = ?', [$id, $inv['id']]);
                if ($existing) {
                    $_SESSION['message'] = 'Ten wpis został już zapisany. Nie dodano duplikatu.';
                    break;
                }
                $d = $_SESSION['draft'] ?? [];
                if (($d['step'] ?? 0) !== 4 || !hash_equals($d['id'] ?? '', $id)) throw new InvalidArgumentException('Formularz nie jest gotowy do zapisu.');
                $partData = countingPart($d);
                $part = $partData['nr_partii'];
                $qty = quantity($d['ilosc']);
                $unit = field($d,'jednostka',20);
                $db->beginTransaction();
                $inv = openInventory($db, true);
                $p = draftProduct($db,$inv,$d);
                $catalogId = ensureCatalogProduct($db,$p);
                run($db, 'INSERT INTO pozycje_liczenia (id,inwentaryzacja_id,towar_id,nr_partii,bez_partii,ilosc,jednostka,stanowisko,pracownik) VALUES (?,?,?,?,?,?,?,?,?)',
                    [$id,$inv['id'],$catalogId,$part,$partData['bez_partii'],$qty,$unit,'N/D',field($_SESSION,'worker',100)]);
                $db->commit();
                unset($_SESSION['draft']);
                $_SESSION['message'] = 'Zapisano: '.$p['kod'].' • '.($part === null ? partLabel($part) : 'partia '.$part).' • '.$qty.' '.$d['jednostka'];
                break;
            case 'close':
                if (($_POST['potwierdz'] ?? '') !== 'tak') throw new InvalidArgumentException('Zaznacz potwierdzenie zakończenia liczenia.');
                $db->beginTransaction();
                $inv = openInventory($db, true);
                run($db, "UPDATE inwentaryzacje SET status='zakonczona',data_zakonczenia=NOW() WHERE id=?", [$inv['id']]);
                $db->commit();
                unset($_SESSION['draft']);
                $_SESSION['message'] = 'Zakończono liczenie. Dane są dostępne w podsumowaniu.';
                break;
            default:
                throw new InvalidArgumentException('Nieznana operacja.');
        }
    } catch (InvalidArgumentException $e) {
        if ($db->inTransaction()) $db->rollBack();
        $_SESSION['error'] = $e->getMessage();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log((string)$e);
        $_SESSION['error'] = 'Operacja nie została potwierdzona. Formularz zachowano — możesz spróbować ponownie. Sprawdź także listę zapisów.';
    }
    redirect();
}
$message = $_SESSION['message'] ?? '';
$error = $_SESSION['error'] ?? '';
unset($_SESSION['message'], $_SESSION['error']);
$inv = isset($_SESSION['inventory']) ? inventory($db) : null;
$summary = ($_GET['view'] ?? '') === 'summary';
$d = $_SESSION['draft'] ?? [];
$step = $d['step'] ?? 1;
?>
<!doctype html>
<html lang="pl">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Inwentura — liczenie</title><link rel="stylesheet" href="style.css"><script src="search.js" defer></script></head>
<body><main>
<header><div><span class="eyebrow">MAGAZYN / INWENTURA</span><h1><?= $inv ? h($inv['nazwa']) : 'Liczenie towarów' ?></h1></div><span class="badge"><?= $inv ? h($inv['status']) : 'Liczenie lokalne' ?></span></header>
<?php if ($message): ?><p class="notice success" role="status"><?= h($message) ?></p><?php endif ?>
<?php if ($error): ?><p class="notice error" role="alert"><?= h($error) ?></p><?php endif ?>
<?php if (!$inv):
    $_SESSION['create_id'] ??= uuid();
    $inventories = rows($db, 'SELECT * FROM inwentaryzacje ORDER BY data_utworzenia DESC');
    $warehouseList = warehouses($db);
    $countProducts = rows($db, 'SELECT COUNT(DISTINCT kod) AS n FROM import_stanow_csv')[0]['n'];
?>
<p>Połączenie z bazą działa. Towary z CSV: <strong><?= h($countProducts) ?></strong>.</p>
<?php if (!$countProducts): ?><p class="notice">Brak towarów w imporcie. Wgraj CSV do tabeli <code>import_stanow_csv</code>.</p><?php endif ?>
<div class="grid">
<section class="card"><h2>Nowe liczenie</h2>
<form method="post"><?= csrf() ?><input type="hidden" name="action" value="create"><input type="hidden" name="create_id" value="<?= h($_SESSION['create_id']) ?>">
<label>Nazwa liczenia<input name="nazwa" required maxlength="200" placeholder="Inwentaryzacja listopad 2026"></label>
<label>Magazyn<select name="magazyn" required><option value="">— Wybierz magazyn —</option><?php foreach ($warehouseList as $w): ?><option value="<?= h($w['magazyn']) ?>"><?= h($w['magazyn']) ?></option><?php endforeach ?></select></label>
<label>Pracownik<input name="pracownik" required maxlength="100" value="<?= h($_SESSION['worker'] ?? '') ?>"></label><button>Otwórz liczenie</button></form></section>
<section class="card"><h2>Kontynuuj / obejrzyj liczenie</h2>
<?php if ($inventories): ?>
<form method="post"><?= csrf() ?><input type="hidden" name="action" value="choose">
<label>Liczenie<select name="inventory"><?php foreach ($inventories as $i): ?><option value="<?= h($i['id']) ?>"><?= h($i['nazwa'].' / '.$i['magazyn'].' / '.$i['status']) ?></option><?php endforeach ?></select></label>
<label>Pracownik<input name="pracownik" required maxlength="100" value="<?= h($_SESSION['worker'] ?? '') ?>"></label><button>Otwórz</button></form>
<?php else: ?><p>Nie ma jeszcze żadnego liczenia.</p><?php endif ?></section></div>
<?php else: ?>
<p>Magazyn: <strong><?= h($inv['magazyn']) ?></strong> · <?= h($_SESSION['worker'] ?? '') ?></p>
<nav><a href="index.php">Liczenie</a><a href="?view=summary">Podsumowanie</a><form method="post"><?= csrf() ?><input type="hidden" name="action" value="leave"><button class="secondary">Zmień liczenie / pracownika</button></form></nav>
<?php if ($summary || $inv['status'] === 'zakonczona'):
    $totals = rows($db, 'SELECT * FROM v_podsumowanie_liczenia WHERE inwentaryzacja_id=? ORDER BY nr_partii,kod,jednostka', [$inv['id']]);
?>
<section class="card"><h2>Podsumowanie liczenia</h2><p>Rozpoczęto: <?= h($inv['data_utworzenia']) ?>. Stan zestawienia: <?= h(date('Y-m-d H:i:s')) ?>.</p><p class="no-print">Wydrukuj przez Ctrl+P. Eksport XLSX dołączymy w kolejnym etapie.</p>
<div class="table-wrap"><table><thead><tr><th>Partia</th><th>Kod</th><th>EAN</th><th>Nazwa</th><th>Ilość</th><th>JM</th><th>Wpisy</th></tr></thead><tbody>
<?php foreach ($totals as $r): ?><tr><td><?= h(partLabel($r['nr_partii'])) ?></td><td><?= h($r['kod']) ?></td><td><?= h($r['ean']) ?></td><td><?= h($r['nazwa']) ?></td><td class="number"><?= h(str_replace('.',',',$r['ilosc_policzona'])) ?></td><td><?= h($r['jednostka']) ?></td><td><?= h($r['liczba_wpisow']) ?></td></tr><?php endforeach ?>
<?php if (!$totals): ?><tr><td colspan="7">Brak zapisanych pozycji.</td></tr><?php endif ?></tbody></table></div></section>
<?php else: ?>
<section class="card"><p class="eyebrow">KROK <?= h($step) ?> Z 4 · TOWAR → PARTIA → ILOŚĆ → ZAPIS</p>
<?php if ($step === 1): ?>
<h2>Wskaż towar</h2>
<form method="post" id="search-form"><?= csrf() ?><input type="hidden" name="action" value="search">
<label>Kod, EAN lub nazwa<input id="search-query" name="q" autofocus required maxlength="255" autocomplete="off" value="<?= h(is_string($_GET['q'] ?? null) ? $_GET['q'] : '') ?>" placeholder="Zeskanuj, wklej lub wpisz fragment"></label><button>Szukaj / wybierz</button></form>
<div id="search-results" aria-live="polite">
<?php
if (isset($_GET['q'])) {
    try {
        $found = searchProducts($db,$inv['magazyn'],field($_GET,'q',255));
        if (!$found) echo '<p class="notice">Brak towaru w wybranym magazynie. Spróbuj innego fragmentu lub wpisz dane ręcznie.</p>';
        if (count($found)>50) echo '<p class="notice">Pokazano pierwsze 50 wyników. Doprecyzuj wyszukiwanie.</p>';
        foreach (array_slice($found,0,50) as $p): ?>
<form method="post" class="result"><?= csrf() ?><input type="hidden" name="action" value="select"><input type="hidden" name="kod" value="<?= h($p['kod']) ?>"><div><strong><?= h($p['nazwa']) ?></strong><br>Kod: <?= h($p['kod']) ?> · EAN: <?= h($p['ean'] ?? 'brak') ?> · <?= h($p['jednostka']) ?></div><button>Wybierz</button></form>
<?php endforeach;
    } catch (InvalidArgumentException $e) { echo '<p class="notice error">'.h($e->getMessage()).'</p>'; }
} ?>
</div>
<details><summary>Wpisz towar ręcznie (brak w CSV)</summary>
<form method="post"><?= csrf() ?><input type="hidden" name="action" value="manual">
<label>Kod towaru<input name="kod" required maxlength="100" autocomplete="off"></label>
<label>EAN (opcjonalnie)<input name="ean" maxlength="100" autocomplete="off"></label>
<label>Nazwa towaru<input name="nazwa" required maxlength="255"></label>
<label>Jednostka miary<input name="jednostka" required maxlength="20" placeholder="np. kg, szt."></label>
<p>Jeżeli kod już istnieje, aplikacja użyje danych przypisanego towaru.</p><button>Dalej — partia</button></form></details>
<?php else: $p = draftProduct($db,$inv,$d); ?>
<p class="product"><strong><?= h($p['nazwa']) ?></strong><br>Kod: <?= h($p['kod']) ?> · EAN: <?= h($p['ean'] ?? 'brak') ?></p>
<?php if ($step === 2):
    $suggestions = partSuggestions($db, $inv, $p);
    $parts = $suggestions['parts'];
?>
<h2>Podaj numer partii / paczki</h2>
<?php foreach ($suggestions['warnings'] as $warning): ?><p class="notice" role="status"><?= h($warning) ?></p><?php endforeach ?>
<?php if ($parts): ?>
<form method="post"><?= csrf() ?><input type="hidden" name="action" value="part"><input type="hidden" name="partia_tryb" value="numer">
<label>Partie tego towaru w magazynie <?= h($inv['magazyn']) ?>
<select name="nr_partii" required><option value="">— Wybierz numer partii —</option>
<?php foreach ($parts as $part): ?><option value="<?= h($part) ?>"><?= h($part) ?></option><?php endforeach ?>
</select></label>
<button>Dalej — z wybraną partią</button></form>
<p>Możesz wybrać numer z listy albo wpisać go samodzielnie poniżej.</p>
<?php elseif (!$suggestions['warnings']): ?>
<p class="notice">Brak podpowiedzi dla tego towaru w magazynie <?= h($inv['magazyn']) ?>. Wpisz numer z towaru ręcznie albo świadomie wybierz towar bez partii.</p>
<?php endif ?>
<?php if ($suggestions['without_number']): ?><p class="notice">W danych magazynowych tego towaru są także pozycje bez numeru partii. Sprawdź oznaczenie na towarze — brak numeru w danych nie przesądza o braku partii.</p><?php endif ?>
<form method="post"><?= csrf() ?><input type="hidden" name="action" value="part">
<label class="check"><input type="radio" name="partia_tryb" value="numer" <?= ($d['partia_tryb'] ?? 'numer') === 'numer' ? 'checked' : '' ?>> Towar z numerem partii</label>
<label>Numer partii<input name="nr_partii" list="partie" maxlength="150" autofocus autocomplete="off" value="<?= h($d['nr_partii'] ?? '') ?>" placeholder="Wpisz ręcznie lub wybierz podpowiedź"></label>
<datalist id="partie"><?php foreach ($parts as $part): ?><option value="<?= h($part) ?>"></option><?php endforeach ?></datalist>
<label class="check"><input type="radio" name="partia_tryb" value="brak" <?= ($d['partia_tryb'] ?? 'numer') === 'brak' ? 'checked' : '' ?>> Towar bez partii (np. sprzed wdrożenia produkcji)</label>
<p>Jeśli towar ma partię, wpisz jej numer. Jeśli faktycznie nie ma partii, wybierz drugą opcję i pozostaw pole numeru puste. Sam brak podpowiedzi nie oznacza braku partii na towarze.</p>
<button>Dalej — ilość</button></form>
<?php elseif ($step === 3): ?>
<h2>Podaj ilość</h2><p>Partia: <strong><?= h(partLabel($d['nr_partii'])) ?></strong></p>
<form method="post"><?= csrf() ?><input type="hidden" name="action" value="quantity"><label>Ilość<input name="ilosc" inputmode="decimal" required maxlength="30" autofocus value="<?= h($d['ilosc'] ?? '') ?>" placeholder="np. 12,50"></label><label>Jednostka<input name="jednostka" list="jednostki" required maxlength="20" value="<?= h($d['jednostka'] ?? $p['jednostka']) ?>"></label><datalist id="jednostki"><?php foreach (array_unique([$p['jednostka'],'kg','szt.']) as $u): ?><option value="<?= h($u) ?>"></option><?php endforeach ?></datalist><p>Zmiana jednostki nie przelicza ilości.</p><button>Dalej — sprawdź zapis</button></form>
<?php else: ?>
<h2>Sprawdź i zapisz</h2><p>Partia: <strong><?= h(partLabel($d['nr_partii'])) ?></strong></p><p class="quantity"><?= h(str_replace('.',',',$d['ilosc']).' '.$d['jednostka']) ?></p>
<form method="post"><?= csrf() ?><input type="hidden" name="action" value="save"><input type="hidden" name="entry_id" value="<?= h($d['id']) ?>"><button autofocus>Zapisz towar</button></form>
<?php endif ?>
<div class="actions"><form method="post"><?= csrf() ?><input type="hidden" name="action" value="back"><button class="secondary">Wstecz</button></form><form method="post"><?= csrf() ?><input type="hidden" name="action" value="cancel"><button class="secondary">Anuluj wpis</button></form></div>
<?php endif ?></section>
<?php
$count = rows($db,'SELECT COUNT(*) AS n FROM pozycje_liczenia WHERE inwentaryzacja_id=?',[$inv['id']])[0]['n'];
$recent = rows($db,'SELECT p.*,t.kod,t.nazwa FROM pozycje_liczenia p JOIN towary t ON t.id=p.towar_id WHERE p.inwentaryzacja_id=? ORDER BY p.data_zapisu DESC,p.id DESC LIMIT 20',[$inv['id']]);
?>
<section class="card"><h2>Ostatnie wpisy <span class="badge">Łącznie: <?= h($count) ?></span></h2><div class="table-wrap"><table><thead><tr><th>Kod / nazwa</th><th>Partia</th><th>Ilość</th><th>JM</th><th>Pracownik / czas</th></tr></thead><tbody><?php foreach ($recent as $r): ?><tr><td><strong><?= h($r['kod']) ?></strong><br><?= h($r['nazwa']) ?></td><td><?= h(partLabel($r['nr_partii'])) ?></td><td class="number"><?= h(str_replace('.',',',$r['ilosc'])) ?></td><td><?= h($r['jednostka']) ?></td><td><?= h($r['pracownik']) ?><br><?= h($r['data_zapisu']) ?></td></tr><?php endforeach ?><?php if (!$recent): ?><tr><td colspan="5">Brak wpisów. Dodaj pierwszy towar.</td></tr><?php endif ?></tbody></table></div></section>
<section class="card"><details><summary>Zakończenie liczenia</summary><p>Zakończenie blokuje nowe wpisy. Niezapisany formularz zostanie porzucony.</p><form method="post"><?= csrf() ?><input type="hidden" name="action" value="close"><label class="check"><input type="checkbox" name="potwierdz" value="tak" required> Potwierdzam zakończenie liczenia.</label><button class="danger">Zakończ liczenie</button></form></details></section>
<?php endif; endif ?>
<footer>Inwentura · kartoteka CSV · dane zapisują się w lokalnej bazie</footer>
</main></body></html>
