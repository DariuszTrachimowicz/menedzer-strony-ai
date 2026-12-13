#!/usr/bin/env bash
# Jedno polecenie testów: bash tests/run.sh
# W kontenerze php:8.3-cli (repo tylko do odczytu) sprawdza składnię każdego śledzonego pliku PHP
# i uruchamia wszystkie testy bez WordPressa: tests/**/test-*.php poza tests/integration/.
# Kod wyjścia 1, gdy cokolwiek padło. Wymaga Dockera; działa w Git Bash na Windows.
# Wewnątrz kontenera (albo z lokalnym PHP): ASM_TESTS_INSIDE=1 bash tests/run.sh
set -u
cd "$(dirname "$0")/.."

if [ "${ASM_TESTS_INSIDE:-}" != "1" ]; then
    # Lista z Gita powstaje na hoście: w obrazie php nie ma gita. Nieśledzone testy też wchodzą, żeby nowy test działał przed commitem.
    files="$(git ls-files -- '*.php'; git ls-files --others --exclude-standard -- '*.php')"
    root="$(pwd -W 2>/dev/null || pwd)"
    # Źródła WordPressa (prawdziwy wp_kses_post) są opcjonalne: ASM_WP_SRC=C:/sciezka/do/WordPress/src. Bez nich test kses jest pomijany.
    wp=(); [ -f "${ASM_WP_SRC:-}/wp-includes/kses.php" ] && wp=(-v "$ASM_WP_SRC:/wp:ro")
    printf '%s\n' "$files" | MSYS_NO_PATHCONV=1 docker run --rm -i -e ASM_TESTS_INSIDE=1 -e ASM_STRICT="${ASM_STRICT:-}" -v "$root:/app:ro" "${wp[@]}" -w /app php:8.3-cli bash tests/run.sh
    exit $?
fi

files="$(cat | tr -d '\r' | sort -u)"
[ -n "$files" ] || { echo "BŁĄD: pusta lista plików PHP."; exit 1; }
failed=0; lint=0; tests=0; skipped=0

echo "== Składnia (php -l) =="
while IFS= read -r file; do
    [ -f "$file" ] || continue
    lint=$((lint + 1))
    if ! out="$(php -l "$file" 2>&1)"; then echo "BŁĄD  $file"; echo "$out"; failed=$((failed + 1)); fi
done <<< "$files"
echo "sprawdzono plików: $lint"

echo "== Testy bez WordPressa =="
while IFS= read -r file; do
    case "$file" in tests/integration/*) continue ;; tests/*/test-*.php|tests/test-*.php) ;; *) continue ;; esac
    [ -f "$file" ] || continue
    tests=$((tests + 1))
    out="$(php -d zend.assertions=1 -d assert.exception=1 "$file" 2>&1)"; code=$?
    if [ $code -eq 0 ] && printf '%s\n' "$out" | grep -q '^POMINIĘTO'; then
        # Pominięty test nie jest zaliczony; przy budowaniu wydania (ASM_STRICT=1) to błąd.
        echo "POMIN $file"; printf '%s\n' "$out" | grep '^POMINIĘTO'; skipped=$((skipped + 1))
        [ "${ASM_STRICT:-}" = "1" ] && failed=$((failed + 1))
    elif [ $code -eq 0 ]; then
        echo "OK    $file"
    else
        echo "BŁĄD  $file (kod $code)"; echo "$out"; failed=$((failed + 1))
    fi
done <<< "$files"
echo "uruchomiono testów: $tests, pominięto: $skipped"
[ "$tests" -gt 0 ] || { echo "BŁĄD: nie znaleziono żadnego testu."; exit 1; }

if [ "$failed" -gt 0 ]; then echo "WYNIK: BŁĘDY ($failed)"; exit 1; fi
echo "WYNIK: OK"
