"""Buduje paczkę wydania: python build.py -> dist/ai-site-manager-<wersja>.zip i plik .sha256 obok.
Wydanie: gh release create v<wersja> dist/ai-site-manager-<wersja>.zip dist/ai-site-manager-<wersja>.zip.sha256 --title <wersja> --notes "..."
Paczka zawiera tylko pliki śledzone w Gicie (git ls-files), więc lokalny .env, .claude/ czy pliki
tymczasowe edytora nie trafią na strony klientów. Przed budową skrypt wymaga czystego drzewa
(--allow-dirty wyłącza), tej samej wersji we wszystkich plikach i zielonego tests/run.sh (--skip-tests wyłącza).
Aktualizator porównuje sumę z pliku .sha256, jeśli jest w wydaniu.
"""
import argparse, os, re, subprocess, sys, zipfile, hashlib

root = os.path.dirname(os.path.abspath(__file__))


def read(name):
    return open(os.path.join(root, name), encoding='utf-8').read()


def versions():
    """Każde miejsce, w którym wydanie niesie numer wersji. Brak dopasowania też jest błędem."""
    places = {
        'ai-site-manager.php, nagłówek Version': (read('ai-site-manager.php'), r'^\s*\*?\s*Version:\s*([\d.]+)\s*$'),
        'ai-site-manager.php, ASM_VERSION': (read('ai-site-manager.php'), r"define\('ASM_VERSION', '([\d.]+)'\)"),
        'readme.txt, Stable tag': (read('readme.txt'), r'^Stable tag:\s*([\d.]+)\s*$'),
        'readme.txt, nazwa paczki': (read('readme.txt'), r'ai-site-manager-(\d+\.\d+\.\d+)\.zip'),
        'readme.txt, najnowszy wpis Changelog': (read('readme.txt').split('== Changelog ==', 1)[-1], r'^= (\d+\.\d+\.\d+)\b'),
        'README.md, nagłówek': (read('README.md'), r'^# .*?(\d+\.\d+\.\d+)\s*$'),
        'CHANGELOG.md, najnowszy wpis': (read('CHANGELOG.md'), r'^## \[?(\d+\.\d+\.\d+)\b'),
    }
    found = {}
    for place, (text, pattern) in places.items():
        match = re.search(pattern, text, re.M)
        found[place] = match.group(1) if match else None
    return found


def main():
    parser = argparse.ArgumentParser(description='Buduje paczkę wydania Menedżera Strony AI.')
    parser.add_argument('--allow-dirty', action='store_true', help='buduj mimo niezatwierdzonych albo nieśledzonych plików')
    parser.add_argument('--skip-tests', action='store_true', help='nie uruchamiaj tests/run.sh')
    parser.add_argument('--out', default=os.path.join(root, 'dist'), help='katalog wyjściowy (domyślnie dist)')
    args = parser.parse_args()

    dirty = subprocess.run(['git', 'status', '--porcelain'], cwd=root, capture_output=True, check=True).stdout.decode('utf-8').strip()
    if dirty and not args.allow_dirty:
        sys.exit('BŁĄD: drzewo robocze nie jest czyste. Nieśledzone pliki nie weszłyby do paczki, a niezatwierdzone zmiany by weszły.\n'
                 + dirty + '\nZatwierdź zmiany albo użyj --allow-dirty.')
    found = versions()
    if None in found.values() or len(set(found.values())) != 1:
        sys.exit('BŁĄD: wersja nie jest taka sama we wszystkich miejscach:\n'
                 + '\n'.join(f'  {place}: {value or "nie znaleziono"}' for place, value in found.items()))
    version = found['ai-site-manager.php, ASM_VERSION']
    if not args.skip_tests:
        bash = 'bash'
        if os.name == 'nt':
            # Na Windows samo „bash” z Pythona trafia w WSL z System32, dlatego bierzemy powłokę Gita.
            git_bash = os.path.normpath(os.path.join(subprocess.run(['git', '--exec-path'], capture_output=True, check=True).stdout.decode('utf-8').strip(), '..', '..', '..', 'bin', 'bash.exe'))
            bash = git_bash if os.path.isfile(git_bash) else bash
        # Wydanie wymaga także testu na prawdziwym wp_kses_post: ASM_WP_SRC wskazuje źródła WordPressa.
        if subprocess.run([bash, 'tests/run.sh'], cwd=root, env=dict(os.environ, ASM_STRICT='1')).returncode != 0:
            sys.exit('BŁĄD: tests/run.sh nie przechodzi albo pomija test (ustaw ASM_WP_SRC na katalog src WordPressa). Paczka nie została zbudowana.')

    os.makedirs(args.out, exist_ok=True)
    out = os.path.join(args.out, f'ai-site-manager-{version}.zip')
    skip_dirs = ('.github/', 'tests/', 'dist/')
    skip_files = {'build.py', '.gitignore', 'AGENTS.md', 'CLAUDE.md'}
    tracked = subprocess.run(['git', 'ls-files', '-z'], cwd=root, capture_output=True, check=True).stdout.decode('utf-8').split('\0')
    with zipfile.ZipFile(out, 'w', zipfile.ZIP_DEFLATED) as z:
        for relative in sorted(name for name in tracked if name):
            if relative.startswith(skip_dirs) or relative in skip_files:
                continue
            path = os.path.join(root, relative)
            if os.path.isfile(path):
                z.write(path, 'ai-site-manager/' + relative)
    digest = hashlib.sha256(open(out, 'rb').read()).hexdigest()
    with open(out + '.sha256', 'w', encoding='ascii', newline='\n') as f:
        f.write(f'{digest}  {os.path.basename(out)}\n')
    print(out, digest)


if __name__ == '__main__':
    main()
