# Rollback

## Pojedyncza operacja

1. Pobierz stan przez `GET /asm/v2/operations/{id}`.
2. Jeżeli operacja jest `verified`, `failed` albo `unknown`, wywołaj `POST /asm/v2/operations/{id}/rollback`.
3. Oczekuj stanu `rolled_back`. Cofnięcie wymaga zmierzonego stanu po operacji (od 2.10.0) i zasobu niezmienionego od jej zakończenia; inaczej zwraca `asm_rollback_unavailable` albo `asm_conflict`. Obejmuje tworzenie i edycję treści, opcje, zapis plików oraz terminy.
4. Sprawdź zasób przez API i niezależnie na publicznej stronie.
5. Jeżeli pojawi się `rollback_failed`, nie powtarzaj mutacji. Zachowaj prywatną kopię i przejdź do ręcznego odtworzenia.

## Cała wtyczka

Przy wycofaniu wydania 2.1.0 przywracaj wyłącznie pliki z kontrolą hash i kopii. Nie cofaj bazy danych, schematu, odwołań ani oznaczeń usunięcia. Zachowaj tabele połączeń, OAuth, operacji i audytu oraz install_id. Nie ponawiaj operacji z wynikiem unknown. Starsza wersja może nie obsługiwać OAuth i terminów bez końca; utratę tych funkcji oznacz jawnie, bez wydłużania grantów lub przywracania cofniętego dostępu. Powrót do osobnego modułu wymaga osobnej kontroli operatora i nie usuwa jego zachowanej kopii.

1. Unieważnij dedykowane hasło aplikacji ASM.
2. Włącz tryb serwisowy, jeżeli błąd wpływa na publiczną stronę.
3. Przywróć poprzedni katalog `wp-content/plugins/ai-site-manager` z kopii.
4. Nie usuwaj tabel audytu ani prywatnego magazynu przed wyjaśnieniem operacji w toku.
5. Jeżeli poprzednia wersja używała API v1, pozostaw je wyłączone, dopóki nie zapadnie jawna decyzja o krótkim oknie zgodności.
6. Sprawdź stronę główną, REST, popup, log PHP i ostatnio zmieniany zasób.

## Media i pliki

Prywatne kopie zawierają pliki mediów, które operacja zmienia (zastąpienie i usunięcie: plik główny i warianty, kadrowanie: jeden wariant, zmiana opisu: bez plików), albo pełną treść pliku. Cofnięcie przeniesienia pliku odmawia, gdy stan plików nie odpowiada przeniesieniu. Nie usuwaj katalogu wskazanego przez `ASM_PRIVATE_STORAGE`, dopóki wszystkie operacje nie mają potwierdzonego stanu końcowego.

Automatyczne cofnięcie przez MCP i REST nie obejmuje usunięć, mediów, menu, użytkowników, wtyczek, motywów, przeniesień plików ani SQL. Wpis i komentarz usunięty bez `force` leży w koszu WordPressa. Kopie tych operacji zostają w prywatnym magazynie przez 30 dni i służą do ręcznego odtworzenia. Usunięcie użytkownika wymaga parametru `reassign`, który chroni jego treści przed skasowaniem.

## Baza danych

Operacji SQL wtyczka nie cofa automatycznie. Polecenia `rollback_sql` zatwierdzone podczas preview są zapisane w operacji do ręcznego użycia. Odtwórz wskazane tabele lub rekordy z backupu stagingowego albo hostingowego. Nie uruchamiaj ponownie tego samego SQL z nowym kluczem idempotencji.

## Rdzeń WordPressa

Automatyczny rollback rdzenia nie jest deklarowany jako bezpieczny. Przywróć pliki rdzenia i zgodny snapshot bazy z narzędzia hostingu, a następnie sprawdź wersję bazy przez `wp core update-db` tylko wtedy, gdy wymaga tego przywrócona wersja.
