# Inwentura — pierwszy działający etap PHP/HTML

Wymagania: PHP 8.2 (PDO MySQL), Apache z XAMPP, istniejąca baza `inwentura` utworzona wcześniejszym skryptem dla MariaDB 10.4.32. Bez Composer i dodatkowych bibliotek. Brak zewnętrznych zasobów — aplikacja pracuje lokalnie bez internetu.

## 1. Pliki

Rozpakuj folder `inwentura` do **C:\xampp\inwentura** — poza `htdocs`.

- `public/index.php` — ekran i obsługa żądań formularza.
- `public/style.css` — wygląd i wydruk.
- `src/bootstrap.php` — sesja i połączenie PDO.
- `src/functions.php` — walidacja i funkcje pomocnicze.
- `config/database.php` — dane połączenia z bazą.
- `tests/validation.php` — testy walidacji.

Pliki PHP zawierają pełny kod. Nie trzeba dopisywać fragmentów ani zmieniać struktury bazy.

## 2. Dane bazy

Otwórz `C:\xampp\inwentura\config\database.php`.
Domyślnie: host 127.0.0.1, port 3306, baza inwentura, użytkownik root i puste hasło. To ustawienia lokalnego XAMPP — jeśli nadałeś hasło lub zmieniłeś port, wpisz swoje dane. Nie podawaj haseł na czacie.

## 3. Apache — osobny lokalny port

Otwórz **C:\xampp\apache\conf\httpd.conf**, na końcu dopisz poniższy blok tylko raz. Zachowaj dotychczasową konfigurację.

```apache
Listen 127.0.0.1:8081

<VirtualHost 127.0.0.1:8081>
    ServerName localhost
    DocumentRoot "C:/xampp/inwentura/public"

    <Directory "C:/xampp/inwentura/public">
        Options -Indexes
        AllowOverride None
        Require local
        DirectoryIndex index.php
    </Directory>
</VirtualHost>
```

Jeżeli XAMPP jest na innym dysku lub w innym katalogu, zmień ścieżki w obu miejscach. Port 8081 musi być wolny. Ten adres służy przeglądarce na tym laptopie; skaner Bluetooth HID wpisuje tekst jak klawiatura. Nie udostępnia to aplikacji czytnikowi z własną przeglądarką przez sieć — taki tryb wymaga osobnej konfiguracji.

Przed restartem sprawdź konfigurację w CMD:

```bat
C:\xampp\apache\bin\httpd.exe -t
```

Oczekiwane: `Syntax OK`. Następnie zrestartuj Apache (Stop/Start), uruchom bazę i otwórz:

**http://127.0.0.1:8081/**

Konfiguracja oraz logika pozostają poza DocumentRoot. Wejście na `/config/database.php` ma zwrócić 404.

## 4. Pierwsze liczenie

1. Strona potwierdzi połączenie i wyświetli liczbę aktywnych towarów. Jeśli wynosi 0, wgraj kartotekę do istniejącej tabeli `towary`.
2. Utwórz liczenie, podając nazwę, magazyn, stanowisko (np. LAPTOP-01) i pracownika. To oznaczenia wpisów, nie logowanie.
3. Wybierz wyszukiwanie po EAN, kodzie lub fragmencie nazwy. Zeskanuj/wpisz i naciśnij Enter, następnie kliknij Wybierz przy właściwym towarze. Jednoznaczny wybór chroni przed pomyłką przy powtarzającym się EAN.
4. Wpisz partię. Pole przyjmuje dowolny niepusty tekst do 150 znaków, także 001/A/2026. Podpowiedzi pojawią się po wgraniu stanów z partiami i przypisaniu importu do bieżącego spisu. Nie wybieramy partii za pracownika.
5. Podaj dodatnią ilość, maks. 2 miejsca po przecinku, oraz jednostkę. Przecinek i kropka są obsługiwane. Zmiana jednostki nie przelicza ilości.
6. Sprawdź podsumowanie i kliknij Zapisz towar. Formularz wróci do wyszukiwania, a wpis pojawi się na liście.
7. Podsumowanie pokazuje wszystkie pozycje pogrupowane po towarze, partii i jednostce dla bieżącego spisu. Ctrl+P drukuje zestawienie.
8. Zakończenie wymaga zaznaczenia potwierdzenia i blokuje dalsze wpisy w tym liczeniu. Nie zamykaj właściwego spisu, zanim skończysz sprawdzanie danych.

Formularz działa bez JavaScript: przeglądarka sprawdza obowiązkowe pola, a PHP weryfikuje kolejność oraz wszystkie wartości. Przejście między etapami odświeża stronę. Po każdej operacji POST następuje przekierowanie, więc F5 nie powtarza zapisu. UUID pozycji stanowi dodatkową ochronę w bazie. Ponowienie tego samego żądania nie powinno tworzyć nowej pozycji; nowy świadomy skan otrzymuje nowy identyfikator.

## 5. Testy na Twoim XAMPP

Test walidacji w CMD:

```bat
C:\xampp\php\php.exe C:\xampp\inwentura\tests\validation.php
```

Oczekiwany wynik: `OK: 24 testów.`

W osobnym liczeniu testowym sprawdź:

- ten sam towar i partia: 10 kg + 15 kg = 25 kg w podsumowaniu;
- ten sam towar, inna partia: 8 kg osobno;
- ta sama partia i towar, ale jednostka szt.: osobny wiersz;
- pusta partia, 0, -1, 1,234, 1e3 — odrzucenie;
- 1,25 oraz 1.25 — poprawny zapis 1,25;
- ręczny kod i towar bez EAN — poprawne wyszukanie;
- brak towaru — komunikat, bez możliwości zapisu;
- partia 001/A/2026 zachowuje zera;
- F5 po zapisie i ponowienie starego formularza zapisu — bez duplikatu;
- dwa osobne spisy — oddzielne listy i sumy;
- partia `<b>TEST</b>` wyświetla się jako tekst, nie HTML;
- zakończony spis pokazuje zestawienie i nie przyjmuje nowych wpisów;
- fizyczny skaner: znaki trafiają do pola, Enter wyszukuje.

## 6. Zakres tej wersji

Gotowe: połączenie z istniejącą bazą, tworzenie i wybór spisu, oznaczenie pracownika i stanowiska, wyszukiwanie, obowiązkowa partia z podpowiedziami, ilości, zapis, 20 ostatnich wpisów i licznik, podsumowanie do wydruku oraz zakończenie.

Kolejne etapy: edycja/usuwanie z potwierdzeniem, eksport XLSX, pakiet wspólnego spisu oraz eksport/import między laptopami. Nie twórz niezależnie tego samego rzeczywistego spisu na wielu laptopach — do scalania muszą otrzymać wspólne ID. Na razie testujemy na jednym komputerze. Nie ma jeszcze automatycznego porównywania z ERP ani synchronizacji. Stany ERP są źródłem podpowiedzi partii, nie są aktualizowane podczas liczenia.

Cofnięcie w formularzu pozwala poprawić dane PRZED zapisem. Edycja już zapisanych pozycji będzie osobnym krokiem; podczas testów używaj osobnego spisu.

Kody towarów i partie w ustalonym schemacie rozróżniają wielkość liter. Wyszukiwanie po nazwie jest niewrażliwe na wielkość liter zgodnie z porównywaniem w bazie. Spacje na brzegach wprowadzanych wartości są usuwane.

Błędy techniczne trafiają do logu PHP/Apache (w typowym XAMPP: C:\xampp\apache\logs\error.log). Użytkownik nie widzi hasła ani komunikatu SQL.

## Weryfikacja przygotowanej paczki

W środowisku przygotowania wykonano 24 testy walidacji na PHP 8.5.12 (WebAssembly) — wszystkie przeszły. Wszystkie pliki PHP przeszły analizę składni parserem ustawionym na PHP 8.2; główny plik także lint PHP. Nie wykonano integracji z Twoją MariaDB 10.4.32 ani testu fizycznego skanera. Testy w sekcji 5 należy wykonać w XAMPP przed użyciem do właściwego spisu.
