#!/usr/bin/env python3
"""
Canlıya yayın: son yayından bu yana git'te değişen dosyaları FTPS ile
muhasebe.beyogluotoyedekparca.com'a yükler.

Kullanım (proje klasöründe):
    python3 tools/yayinla.py            → DENEME: sadece ne yükleneceğini listeler
    python3 tools/yayinla.py --yukle    → gerçekten yükler
    python3 tools/yayinla.py --parola   → FTP parolasını Mac Anahtar Zinciri'ne kaydeder/günceller

Kurallar:
- Sadece commit edilmiş ve GitHub'a gönderilmiş kod yayınlanır.
- Son yayınlanan commit .git/yayin_son_commit dosyasında tutulur (depoya girmez).
- Sunucuya özel dosyalara (config.local.php, uploads, yedekler, loglar) asla dokunulmaz.
- Git'te silinen dosyalar sunucudan SİLİNMEZ, sadece listelenir.
"""
import ftplib, fnmatch, getpass, os, ssl, subprocess, sys, urllib.request

HOST = '185.165.46.94'
USER = 'muhasebe@beyogluotoyedekparca.com'
REMOTE_ROOT = '/public_html'
SITE = 'https://muhasebe.beyogluotoyedekparca.com'
KEYCHAIN_SERVICE = HOST

HARIC = [
    '.git*', '*/.git*', '.github/*', 'tools/*',
    'includes/config.local.php', 'config.php', 'backup_db.php',
    'uploads/*', 'backups/*', 'logs/*', 'mail_logs/*',
    '*.log', 'md/*', 'KURULUM.md', 'README.md', '*.zip', '*.sql', '*.gz',
]

KOK = subprocess.check_output(['git', 'rev-parse', '--show-toplevel'], text=True).strip()
os.chdir(KOK)
SON_DOSYA = os.path.join(KOK, '.git', 'yayin_son_commit')


def git(*a):
    return subprocess.check_output(['git', *a], text=True).strip()


def dur(msg):
    print('\n❌ ' + msg)
    sys.exit(1)


def parola_oku():
    r = subprocess.run(['security', 'find-internet-password', '-s', KEYCHAIN_SERVICE, '-a', USER, '-w'],
                       capture_output=True, text=True)
    return r.stdout.strip() if r.returncode == 0 else None


def parola_kaydet():
    pw = getpass.getpass(f'{USER} için FTP parolası (yazarken görünmez): ').strip()
    if not pw:
        dur('Parola boş.')
    subprocess.run(['security', 'add-internet-password', '-U', '-s', KEYCHAIN_SERVICE, '-a', USER,
                    '-r', 'ftp ', '-w', pw], check=True)
    print('✅ Parola Anahtar Zinciri\'ne kaydedildi.')
    return pw


def baglan(pw):
    ctx = ssl.create_default_context()
    ctx.check_hostname = False
    ctx.verify_mode = ssl.CERT_NONE
    f = ftplib.FTP_TLS(context=ctx, timeout=60)
    f.connect(HOST, 21)
    try:
        f.login(USER, pw)
    except ftplib.error_perm:
        dur('FTP parolası hatalı. Güncellemek için: python3 tools/yayinla.py --parola')
    f.prot_p()
    return f


def haric_mi(yol):
    return any(fnmatch.fnmatch(yol, d) for d in HARIC)


def klasor_olustur(f, uzak_klasor, var):
    parca = ''
    for p in uzak_klasor.strip('/').split('/'):
        parca += '/' + p
        if parca in var:
            continue
        try:
            f.mkd(parca)
        except ftplib.error_perm:
            pass
        var.add(parca)


def main():
    arg = set(sys.argv[1:])
    if '--parola' in arg:
        parola_kaydet()
        return
    yukle = '--yukle' in arg

    # 1) Kod durumu
    if git('status', '--porcelain', '--untracked-files=no'):
        dur('Commit edilmemiş değişiklik var. Önce commit edin.')
    head = git('rev-parse', 'HEAD')
    subprocess.run(['git', 'fetch', '-q', 'origin'], check=False)
    try:
        uzak = git('rev-parse', 'origin/main')
    except subprocess.CalledProcessError:
        uzak = ''
    if uzak != head:
        dur('Bu kod GitHub\'a gönderilmemiş. Önce: git push')

    if not os.path.exists(SON_DOSYA):
        dur(f'Son yayın bilgisi yok ({SON_DOSYA}).')
    son = open(SON_DOSYA).read().strip()
    if son == head:
        print('✅ Sunucu zaten güncel (' + head[:7] + '). Yüklenecek bir şey yok.')
        return

    # 2) Değişen dosyalar
    yuklenecek, silinen, atlanan = [], [], []
    for satir in git('diff', '--name-status', '--no-renames', son, head).splitlines():
        durum, yol = satir.split('\t', 1)
        if haric_mi(yol):
            atlanan.append(yol)
        elif durum == 'D':
            silinen.append(yol)
        else:
            yuklenecek.append(yol)

    print(f'Son yayın: {son[:7]}  →  Şimdi: {head[:7]}\n')
    print(git('log', '--oneline', f'{son}..{head}'), '\n')
    print(f'⬆️  Yüklenecek ({len(yuklenecek)}):')
    for y in yuklenecek:
        print('   ', y)
    if silinen:
        print(f'\n🗑  Git\'te silinmiş, sunucuda ELLE silinmesi gerekebilir ({len(silinen)}):')
        for y in silinen:
            print('   ', y)
    if atlanan:
        print(f'\n⏭  Yayına dahil edilmeyen ({len(atlanan)}): ' + ', '.join(atlanan))

    if not yukle:
        print('\nℹ️  DENEME modu: hiçbir şey yüklenmedi. Yüklemek için: python3 tools/yayinla.py --yukle')
        return
    if not yuklenecek:
        open(SON_DOSYA, 'w').write(head + '\n')
        print('\n✅ Yüklenecek dosya yok, yayın bilgisi güncellendi.')
        return

    # 3) Yükle
    pw = parola_oku() or parola_kaydet()
    f = baglan(pw)
    var = set()
    for y in yuklenecek:
        uzak_yol = f'{REMOTE_ROOT}/{y}'
        klasor_olustur(f, os.path.dirname(uzak_yol), var)
        with open(y, 'rb') as fh:
            f.storbinary('STOR ' + uzak_yol, fh)
        print('   ✓', y)
    f.quit()
    open(SON_DOSYA, 'w').write(head + '\n')

    # 4) Site kontrolü
    try:
        # Cloudflare varsayılan Python User-Agent'ını bot sayıp 403 veriyor → tarayıcı UA kullan
        istek = urllib.request.Request(SITE + '/login.php', headers={'User-Agent': 'Mozilla/5.0 (yayinla.py site kontrolu)'})
        kod = urllib.request.urlopen(istek, timeout=20).status
    except Exception as e:
        kod = getattr(e, 'code', str(e))
    print(f'\n✅ {len(yuklenecek)} dosya yüklendi. Giriş sayfası: {kod}')
    if kod != 200:
        print('⚠️  Site beklenen cevabı vermedi, hemen kontrol edin!')


if __name__ == '__main__':
    main()
