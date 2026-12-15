# PHP Async Lab

Aynı Symfony 7.4 kodu beş PHP sunucusunda çalışıyor. Amaç hız yarışı değil: her async / paralel yöntem
**ne kadar RAM ve CPU harcıyor**, **çıktısı neye benziyor**, **hangi sunucuda neden çalışmıyor**.

```bash
./start.sh            # kur, başlat, her sunucuyu kontrol et (ilk derleme birkaç dakika)
open http://localhost:8280
```

`./start.sh status | watch | reload | logs | stop | clean` için `./start.sh help`.
Container'lar çökerse (`restart: unless-stopped`) kendiliğinden geri gelir; `status` kaç kez olduğunu ve
çıkış kodunun anlamını gösterir.

Yöntemlerin neden seçildiği, neyin nasıl ölçüldüğü ve sonuçlar: **[docs/ANLATIM.md](docs/ANLATIM.md)**.

| Port | Sunucu | Model |
|---|---|---|
| 8281 | PHP-FPM + nginx | process havuzu, her istek sıfırdan |
| 8282 | FrankenPHP | thread havuzu (ZTS), her istek sıfırdan |
| 8283 | FrankenPHP worker | kernel bellekte kalır |
| 8284 | RoadRunner | Go sunucu + ayakta duran PHP process'leri |
| 8285 | Swoole | PHP içinde event loop + coroutine |

Hepsinde 4 PHP worker var.

## Senaryolar

| Senaryo | Adres | Yöntemler |
|---|---|---|
| I/O bekleme | `/api/io/{method}?requests=5&ms=500&target=local` | sync, fiber, curl-multi, symfony-http-client, guzzle, reactphp, amphp, swoole-coroutine |
| Boşta bekleyen görev | `/api/idle/{method}?tasks=1000&ms=300` | fiber, reactphp, amphp, swoole-coroutine, thread, fork |
| CPU | `/api/cpu/{method}?limit=2000000&workers=4` | sync, fiber, fork, parallel, amphp-thread, amphp-process, spatie-async, symfony-process |

`fiber`, `curl-multi`, `fork`, `parallel` kütüphanesiz, düz PHP ile yazıldı. Kütüphanelerin içinde ne olduğunu görmek için.

Her cevapta şunlar var:

- `output`: yöntemin döndürdüğü şey
- `report.log`: kodun çalışırken yazdığı satırlar, milisaniyesiyle
- `report.spans`: her istek / işçinin başlangıç ve bitişi (zaman çizelgesi)
- `report.checkpoints`: görevler hâlâ beklerken alınan bellek ölçümü
- `report.cpu`: kendi CPU'su, çocukların CPU'su, kullanılan çekirdek sayısı
- `report.memory`: PHP belleği (`memory_get_usage`) ve işletim sistemi belleği (RSS, fork'ta PSS)
- `report.notes.elimizdeki`: async çağrıdan elinize ne geçiyor (`Amp\Future`, `GuzzleHttp\Promise\Promise` ...)

Yöntem o sunucuda çalışamıyorsa 501 ve gerekçesi döner.

## Nasıl ölçülüyor

- **CPU**: `getrusage()` (kendisi + toplanmış çocuklar). amphp gibi çocuğu geç toplayan kütüphanelerde
  işçilerin `/proc/thread-self/stat` ile kendi ölçtüğü CPU kullanılıyor (`children_source`).
- **Tepe RSS**: her çalıştırmadan önce `/proc/self/clear_refs` ile sıfırlanıyor, yoksa kalıcı worker'da eski tepe görünür.
- **Fork belleği**: RSS paylaşılan sayfaları her çocukta yeniden sayıyor (64 çocukta ~1,6 GB görünüyor),
  PSS paylaşılanı bölüyor (~44 MB). Panel PSS'i kullanıyor.
- **Kalıcı worker'lar**: PHP önceki isteklerden kalan belleği tekrar kullandığı için RSS farkı düşük çıkabilir.
  Temiz ölçüm için `docker compose restart <sunucu>` sonrası ilk çalıştırmaya bakın.

## Yakalanan tuzaklar

1. **spatie/async FrankenPHP'yi çökertiyor.** Process geneli SIGCHLD handler + `pcntl_async_signals()`.
   Arkada başka istek varken 3 denemenin birinde exit 139. ZTS'de 501 döndürüyoruz.
2. **Web sunucusunda fork.** Çocuk `exit()` ile çıkarsa FPM'de FastCGI soketine, RoadRunner'da pipe'a yazıyor.
   Çocuk kendini `SIGKILL` ile öldürüyor (`Lab/ForkGuard`). FrankenPHP (çok thread'li Go process'i) ve Swoole'da fork kapalı.
3. **Swoole coroutine içindeki hata dışarı çıkmaz, worker'ı düşürür.** Coroutine içinde yakalanıp sonra fırlatılıyor.
   `Client::get()` hata olunca exception atmıyor, `statusCode` kontrol ediliyor.
4. **`amphp/amp` `async()` fiber'ı hemen başlatmaz**, ReactPHP'nin `async()()` başlatır. Log'da görünüyor.
5. **Symfony HttpClient aynı host'a en fazla 6 bağlantı açar.** `max_host_connections: 50`.
6. **FrankenPHP ve FPM'de `PHP_BINARY` CLI php değil.** spatie ve Symfony Process için `PhpExecutableFinder`.
7. **Swoole io_uring ile derlenirse Docker'da çöküyor** → `IPE_SWOOLE_WITHOUT_IOURING=1`.

## Dış hedef (webhook.site vb.)

Varsayılan hedef yerel `slow-api` container'ı. Gerçek bir dış adrese istek atmak için:

```bash
echo 'EXTERNAL_URL=https://webhook.site/<uuid>' > app/.env.local
docker compose run --rm cli php bin/console cache:clear
docker compose restart frankenphp-worker roadrunner swoole
```

Panelde "Hedef: Dış adres" açılır. Giden istekler o adresin sahibine görünür.

## Kod değişince

Ortam `prod`. Kalıcı worker'lar kodu bellekte tuttuğu için:

```bash
./start.sh reload
```

## Klasörler

```
app/src/Lab/        ölçüm (Run, Usage), ForkGuard, Unsupported
app/src/Io/         I/O yöntemleri
app/src/Idle/       boşta bekleme yöntemleri
app/src/Cpu/        CPU yöntemleri
app/src/Worker/     thread ve process'lerde çalışan saf kod (servis değil)
fe/                 panel: statik HTML + JS, nginx /s/<sunucu>/ altını sunuculara aktarıyor
slow-api/           dış servis taklidi
```
