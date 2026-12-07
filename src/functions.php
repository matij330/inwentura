<?php
declare(strict_types=1);

function h(mixed $value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function field(array $data, string $key, int $max): string {
    $raw = $data[$key] ?? '';
    if (!is_string($raw)) throw new InvalidArgumentException('Nieprawidłowy format pola: ' . $key);
    $value = trim($raw);
    if ($value === '' || !preg_match('//u', $value)
        || preg_match_all('/./us', $value) > $max
        || preg_match('/[\x00-\x1F\x7F]/u', $value)) {
        throw new InvalidArgumentException('Uzupełnij poprawnie pole: ' . $key . ' (maks. ' . $max . ' znaków).');
    }
    return $value;
}
function countingPart(array $data): array {
    $mode = $data['partia_tryb'] ?? 'numer';
    if ($mode === 'brak') {
        $raw = $data['nr_partii'] ?? '';
        if (!is_string($raw) || trim($raw) !== '') {
            throw new InvalidArgumentException('Wybrano towar bez partii. Usuń wpisany numer albo wybierz „Towar z numerem partii”.');
        }
        return ['nr_partii' => null, 'bez_partii' => 1];
    }
    if ($mode !== 'numer') throw new InvalidArgumentException('Wybierz sposób określenia partii.');
    return ['nr_partii' => field($data, 'nr_partii', 150), 'bez_partii' => 0];
}
function partLabel(?string $part): string {
    return $part === null ? 'Towar bez partii' : $part;
}
function quantity(string $raw): string {
    $value = str_replace(',', '.', trim($raw));
    if (!preg_match('/^[0-9]{1,13}(?:\.[0-9]{1,2})?$/D', $value)) {
        throw new InvalidArgumentException('Podaj dodatnią ilość, maksymalnie 2 miejsca po przecinku. Bez spacji i separatorów tysięcy.');
    }
    [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
    $result = (ltrim($whole, '0') ?: '0') . '.' . str_pad($fraction, 2, '0');
    if ($result === '0.00') throw new InvalidArgumentException('Ilość musi być większa od zera.');
    return $result;
}
function uuid(): string {
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    $s = bin2hex($b);
    return substr($s,0,8).'-'.substr($s,8,4).'-'.substr($s,12,4).'-'.substr($s,16,4).'-'.substr($s,20);
}
function rows(PDO $db, string $sql, array $params = []): array {
    $q = $db->prepare($sql);
    $q->execute($params);
    return $q->fetchAll();
}
function run(PDO $db, string $sql, array $params = []): void {
    $q = $db->prepare($sql);
    $q->execute($params);
}
function redirect(): never {
    header('Location: index.php', true, 303);
    exit;
}
function csrf(): string {
    return '<input type="hidden" name="csrf" value="'.h($_SESSION['csrf']).'">';
}
function inventory(PDO $db, bool $lock = false): array {
    $row = rows($db, 'SELECT * FROM inwentaryzacje WHERE id = ?'.($lock ? ' FOR UPDATE' : ''), [$_SESSION['inventory'] ?? '']);
    if (!$row) throw new InvalidArgumentException('Wybierz istniejące liczenie.');
    return $row[0];
}
function openInventory(PDO $db, bool $lock = false): array {
    $inv = inventory($db, $lock);
    if ($inv['status'] !== 'otwarta') throw new InvalidArgumentException('Liczenie jest zakończone.');
    return $inv;
}
/** CSV is the catalog for the selected warehouse. Code, not CSV row ID, identifies a product. */
function warehouses(PDO $db): array {
    return rows($db, "SELECT DISTINCT magazyn FROM import_stanow_csv WHERE TRIM(magazyn) <> '' ORDER BY magazyn");
}
function csvProduct(PDO $db, string $warehouse, string $code): array {
    $found = rows($db, 'SELECT kod,ean,nazwa,jednostka FROM import_stanow_csv WHERE magazyn=? AND kod=? ORDER BY id LIMIT 1', [$warehouse,$code]);
    if (!$found) throw new InvalidArgumentException('Towar nie występuje w wybranym magazynie. Wyszukaj go ponownie lub wpisz ręcznie.');
    return manualProduct(array_replace($found[0], ['ean'=>$found[0]['ean'] ?? '']));
}
function searchProducts(PDO $db, string $warehouse, string $query): array {
    // MIN(id) gives one representative row per code, even if it has many batches.
    // Rank exact code/EAN above fragments; use LOCATE, so % and _ are literal.
    return rows($db, "SELECT c.kod,c.ean,c.nazwa,c.jednostka,m.exact_match
        FROM import_stanow_csv c JOIN (
            SELECT MIN(id) AS first_id, MAX(CASE WHEN kod=? OR ean=? THEN 1 ELSE 0 END) AS exact_match
            FROM import_stanow_csv
            WHERE magazyn=? AND (LOCATE(?,kod)>0 OR LOCATE(?,ean)>0 OR LOCATE(?,nazwa)>0)
            GROUP BY kod
        ) m ON m.first_id=c.id
        ORDER BY m.exact_match DESC,c.nazwa,c.kod LIMIT 51", [$query,$query,$warehouse,$query,$query,$query]);
}
function uniqueMatch(array $found): ?array {
    if (count($found) === 1) return $found[0];
    if (count($found) > 1 && (int)$found[0]['exact_match'] === 1 && (int)$found[1]['exact_match'] === 0) return $found[0];
    return null;
}
function manualProduct(array $data): array {
    $ean = $data['ean'] ?? '';
    if (!is_string($ean)) throw new InvalidArgumentException('Nieprawidłowy EAN.');
    return ['kod'=>field($data,'kod',100), 'ean'=>trim($ean)==='' ? null : field($data,'ean',100),
        'nazwa'=>field($data,'nazwa',255), 'jednostka'=>field($data,'jednostka',20)];
}
function draftProduct(PDO $db, array $inv, array $draft): array {
    if (!isset($draft['product']) || !is_array($draft['product'])) throw new InvalidArgumentException('Wskaż towar ponownie.');
    // Freeze the identified metadata for this entry; new searches always read current CSV.
    return manualProduct(array_replace($draft['product'], ['ean'=>$draft['product']['ean'] ?? '']));
}
/** Keep existing catalog IDs and report/FK compatibility. Insert only on save. */
function ensureCatalogProduct(PDO $db, array $p): int {
    run($db, 'INSERT INTO towary (kod,ean,nazwa,jednostka,aktywny) VALUES (?,?,?,?,1)
        ON DUPLICATE KEY UPDATE id=id', [$p['kod'],$p['ean'] === '' ? null : $p['ean'],$p['nazwa'],$p['jednostka']]);
    $found = rows($db, 'SELECT id FROM towary WHERE kod=?', [$p['kod']]);
    if (!$found) throw new InvalidArgumentException('Nie udało się powiązać kodu z kartoteką. Sprawdź unikalność kodu i EAN.');
    return (int)$found[0]['id'];
}

/** Suggestions from the selected CSV warehouse only, never from another product with the same EAN. */
function partSuggestions(PDO $db, array $inv, array $product): array {
    $parts = [];
    $withoutNumber = false;
    $warnings = [];
    try {
        $records = rows($db, 'SELECT DISTINCT nr_partii FROM import_stanow_csv WHERE kod=? AND magazyn=?', [$product['kod'],$inv['magazyn']]);
        foreach ($records as $record) {
            $number = $record['nr_partii'];
            if ($number === null || trim($number) === '') { $withoutNumber = true; continue; }
            try {
                $number = field(['nr_partii'=>$number], 'nr_partii', 150);
                $parts['part:'.$number] = $number;
            } catch (InvalidArgumentException $e) {
                $warnings[] = 'Pominięto nieprawidłowy numer partii w CSV. Wpisz właściwy numer ręcznie.';
            }
        }
    } catch (PDOException $e) {
        error_log((string)$e);
        $warnings[] = 'Nie udało się odczytać podpowiedzi z CSV. Możesz wpisać numer ręcznie.';
    }
    $parts = array_values($parts);
    sort($parts, SORT_STRING);
    return ['parts'=>$parts,'without_number'=>$withoutNumber,'warnings'=>array_values(array_unique($warnings))];
}
