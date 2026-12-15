# PHP'de async ve paralellik: ne kullandık, neden, ne gördük

Bu belge projeyi anlatırken elinizin altında olsun diye yazıldı. Sayılar 2 Kasım 2026'da bu makinede
(Apple Silicon, 10 çekirdek, Docker/OrbStack) ölçüldü. I/O ve CPU'da her değer ısınma turundan sonraki
3 turun medyanı. Boşta bekleme ölçümlerinde her yöntemden önce sunucu yeniden başlatıldı.

---

## 1. Ne yapmaya çalıştık

Hız yarışı yapmadık. Üç sorunun cevabını aradık:

1. **Kaynak:** Her yöntem ne kadar RAM ve CPU harcıyor?
2. **Çıktı:** Async bir çağrı yaptığınızda elinize ne geçiyor, kod nasıl akıyor?
3. **Uyum:** Hangi yöntem hangi PHP sunucusunda çalışıyor, çalışmıyorsa neden?

Bunun için iki tür iş seçtik, çünkü async ve paralellik farklı sorunları çözüyor:

| İş türü | Ne yapıyor | Darboğaz | Çözüm |
|---|---|---|---|
| **I/O** | Dış servise istek atıp cevabı bekliyor | Bekleme | Beklemeleri üst üste bindirmek (async) |
| **CPU** | Asal sayı sayıyor | İşlemci | Birden fazla çekirdeğe iş vermek (paralel) |

Bir de üçüncü senaryo ekledik: **boşta bekleyen görev**. Hiç iş yok, sadece bekleme. Bekleyen bir
görev (fiber, coroutine, thread, process) RAM'de ne kadar yer kaplıyor, onu görmek için.

---

## 2. Neden beş sunucu

Aynı kod farklı sunucularda farklı davranıyor. Sebep, PHP'nin process'i nasıl yaşattığı:

| Sunucu | Model | Bu proje için neden önemli |
|---|---|---|
| **PHP-FPM** | Process havuzu, her istek sıfırdan başlar | Klasik referans. fork çalışır, thread yok (NTS). |
| **FrankenPHP** | Tek process, içinde thread'ler (ZTS), her istek sıfırdan | Gerçek thread (ext-parallel) sadece ZTS'de var. Ama tek process olduğu için fork ve sinyaller tehlikeli. |
| **FrankenPHP worker** | Aynı, ama kernel bellekte kalıyor | Kalıcı worker'da bellek ve durum istekler arasında taşınıyor. |
| **RoadRunner** | Go sunucu + ayakta duran PHP process'leri | Kalıcı ama NTS. fork çalışır, thread yok. |
| **Swoole** | PHP'nin içinde event loop + coroutine | Bekleme sırasında worker başka isteğe bakabiliyor. Ama pcntl kısıtlı. |

Hepsinde 4 PHP worker var, karşılaştırma adil olsun diye.

---

## 3. Neyi, nasıl ölçtük

### Süre (duvar saati)

İsteğin başından sonuna geçen gerçek zaman (`hrtime()`). Kronometreyle ölçseniz göreceğiniz süre.

### CPU süresi: neden ms ile

**CPU süresi, işlemcinin sizin kodunuzu gerçekten çalıştırdığı toplam zaman.** Bu bir süre, o yüzden
birimi ms. Yüzde değil, çünkü yüzde "hangi zaman aralığında?" sorusunu gerektirir; biz toplam harcamayı
ölçüyoruz.

İki örnek farkı netleştiriyor:

| Durum | Süre | CPU | Ne demek |
|---|---|---|---|
| 10 istek, her biri 500 ms bekliyor (async) | 510 ms | ~10 ms | Process neredeyse hep uyudu. Bekleme CPU yemiyor. |
| Asal sayma, 4 işçi, 4 çekirdek | 320 ms | 1275 ms | 4 çekirdek aynı anda ~320 ms çalıştı: 4 × 320 ≈ 1275. |

Bu yüzden **CPU süresi duvar saatinden büyük olabilir**: aynı anda birden fazla çekirdek çalıştıysa.
Panelde "çekirdek" diye gördüğünüz sayı tam olarak bu oran:

```
çekirdek = toplam CPU süresi / duvar saati
```

- `0,01×` → process bekledi, işlemciyi neredeyse hiç kullanmadı (iyi async)
- `1×` → tek çekirdek sonuna kadar çalıştı
- `3,98×` → 4 çekirdek birden çalıştı (gerçek paralellik)

Yüzde isterseniz: `çekirdek × 100`. `3,98×` = "%398 CPU", `top` komutunun gösterdiği şekilde.

**Nereden okuduk:**

| Kaynak | Neyi verir | Nerede kullandık |
|---|---|---|
| `getrusage(RUSAGE_SELF)` | Process'in kendi CPU'su (user + sys). Thread'ler dahil. | `cpu.self_ms` |
| `getrusage(RUSAGE_CHILDREN)` | `waitpid` ile toplanmış çocuk process'lerin CPU'su | `cpu.children_ms` |
| `/proc/thread-self/stat` | Tek bir thread'in CPU'su | İşçilerin kendi bildirdiği CPU |

Bir tuzak: amphp çocuk process'leri ölçümümüz bittikten sonra topluyor, o yüzden `RUSAGE_CHILDREN`
onları görmüyor. Bu durumda işçilerin kendi ölçtüğünü kullanıyoruz (`children_source: işçilerin bildirdiği`).
İşçi kendi açılışını ölçmediği için bu değer biraz düşük kalıyor, amphp-process'in `3×` görünmesinin bir sebebi bu.

`/proc/.../stat` saniyede 100 tick sayıyor, yani **çözünürlüğü 10 ms**. İşçi CPU'larının 410, 420 gibi
yuvarlak çıkması bundan.

### Bellek: üç farklı sayı

| Ölçü | Nereden | Neyi sayar | Neyi saymaz |
|---|---|---|---|
| **PHP belleği** | `memory_get_usage()` | PHP'nin kendi ayırdığı bellek (değişkenler, nesneler, fiber'ın PHP yığını) | C tarafı: fiber'ın C yığını, curl, Swoole coroutine yığını, thread |
| **RSS** | `/proc/self/status` VmRSS | Process'in RAM'de gerçekten tuttuğu sayfalar | — ama paylaşılan sayfaları her process'te yeniden sayar |
| **PSS** | `/proc/<pid>/smaps_rollup` | RSS gibi, ama paylaşılan sayfayı paylaşan sayısına böler | — fork için en dürüst sayı |

- **Tepe değerler:** `memory_reset_peak_usage()` ve `/proc/self/clear_refs` ile her çalıştırmadan önce
  sıfırlıyoruz. Yoksa kalıcı worker'da önceki isteklerin tepesini görürdük.
- **Boşta bekleme:** Bellek, görevler **hâlâ beklerken** ölçülüyor (`checkpoint`). Bittikten sonra ölçseydik
  hepsi serbest kalmış olurdu.

### Ölçümün sınırları

- **FrankenPHP tek process.** RSS ve CPU bütün thread'leri ve Caddy'yi içeriyor. RSS'in 90 MB görünmesi bu yüzden.
- **Kalıcı worker'lar belleği geri vermiyor.** PHP önceki istekten kalan sayfayı tekrar kullanınca RSS farkı
  düşük çıkıyor. Temiz sayı için sunucuyu yeniden başlatıp ilk çalıştırmaya bakmak lazım (biz öyle yaptık).
- **Panel istekleri sırayla atıyor.** Aynı anda çalışsalar birbirlerinin CPU ve RAM ölçümünü bozarlar.

---

## 4. Senaryo 1: I/O bekleme

**Hedef:** 10 istek, her biri 500 ms bekleyen bir servise. Beklerken ne oluyor?

### Yöntemler

| Yöntem | Kütüphane | Mekanizma | Neden ekledik |
|---|---|---|---|
| `sync` | Symfony HttpClient | Sırayla. Biri bitmeden öbürü başlamaz. | Referans noktası |
| `fiber` | **yok** | Fiber + `stream_select()`, elle yazılmış event loop | Kütüphanelerin içinde ne olduğunu göstermek için |
| `curl-multi` | **yok** | `curl_multi_*`, beklemeyi curl yapıyor | Guzzle ve Symfony HttpClient'ın altındaki şey |
| `symfony-http-client` | symfony/http-client | `request()` beklemez, `stream()` gelen cevabı verir | Symfony projesinde ilk bakılacak yer, ek paket yok |
| `guzzle` | guzzlehttp/guzzle | `getAsync()` → Promise, `unwrap()` bekler | En yaygın HTTP kütüphanesi |
| `reactphp` | react/http + react/async | Event loop + Fiber, `await()` | Fiber tabanlı, kendi event loop'u |
| `amphp` | amphp/http-client | Revolt event loop + Fiber, `async()` → Future | Fiber tabanlı, promise yok |
| `swoole-coroutine` | Swoole eklentisi | Swoole'un C ile yazılmış coroutine'leri | Sunucu seviyesinde async |

### Ölçülenler (Swoole sütunu, diğerleri benzer)

| Yöntem | Süre | CPU | PHP bellek tepe | Elinize geçen |
|---|---|---|---|---|
| sync | 5098 ms | 14 ms | 57 KB | (doğrudan sonuç) |
| fiber | 518 ms | 8 ms | 239 KB | `Fiber` × 10 |
| curl-multi | 513 ms | 13 ms | **29 KB** | `CurlMultiHandle` + 10 `CurlHandle` |
| symfony-http-client | 517 ms | 6 ms | 288 KB | `CurlResponse` × 10 |
| guzzle | 513 ms | 13 ms | 177 KB | `GuzzleHttp\Promise\Promise` × 10 |
| reactphp | 516 ms | 12 ms | 1479 KB | `React\Promise\Promise` × 10 |
| amphp | 515 ms | 11 ms | 917 KB | `Amp\Future` × 10 |
| swoole-coroutine | 520 ms | **4 ms** | 1472 KB | `int` × 10 (coroutine id) |

### Ne gördük

- **Bekleme CPU yemiyor.** 10 × 500 ms = 5 saniyelik bekleme, async yöntemlerin hepsinde 4–14 ms CPU.
  Process `stream_select()` / `curl_multi_select()` içinde uyuyor. Sync bile sadece 14 ms CPU harcıyor;
  sorun CPU değil, worker'ın 5 saniye meşgul kalması.
- **Async yöntemlerin hepsi aynı süreye iniyor** (~510 ms = en yavaş istek). Aralarındaki fark hızda değil,
  bellekte ve kodun yazılışında.
- **Bellek maliyeti kütüphanenin büyüklüğüyle orantılı.** curl-multi 29 KB, elle yazılmış fiber 240 KB,
  ReactPHP ve amphp ~1–1,5 MB. Bunun çoğu kütüphanenin sınıflarının yüklenmesi, istek başına değil.
- **Elinize geçen şey farklı:** Guzzle ve ReactPHP Promise, amphp Future, Swoole düz bir sayı (coroutine id)
  veriyor. Fiber'da elinizde doğrudan `Fiber` nesnesi var.
- **amphp ile ReactPHP'nin farkı log'da görünüyor.** amphp'de "5 future oluştu, fiber'lar henüz başlamadı",
  ReactPHP'de "fiber başladı ve ilk await'te durdu". amphp `async()` fiber'ı sıraya koyuyor,
  ReactPHP'nin `async()()` çağrısı hemen başlatıyor.
- **Zaman çizelgesinde** async yöntemlerde 10 çubuk üst üste, sync'te merdiven gibi.

### Asıl fark: Swoole

Diğer async yöntemlerin hepsi **tek bir isteğin içinde** çalışıyor. İstek bitene kadar o worker başka
istek alamıyor. Swoole'da event loop sunucunun kendisi: bir istek `WaitGroup` ile beklerken aynı worker
başka isteklere cevap veriyor.

---

## 5. Senaryo 2: Boşta bekleyen görev (1000 görev, 300 ms)

**Hedef:** Bekleyen tek bir görev RAM'de ne kadar yer tutuyor? Ölçüm hepsi beklerken alınıyor,
görev sayısına bölünüyor. Thread ve fork pahalı olduğu için 64 ile sınırlı.

### Yöntemler

| Yöntem | Ne açılıyor | Mekanizma |
|---|---|---|
| `fiber` | 1000 `Fiber` | Her fiber `Fiber::suspend()` ile duruyor, biz sırayla uyandırıyoruz |
| `reactphp` | 1000 fiber + timer + promise | `async(fn () => delay())` |
| `amphp` | 1000 fiber + timer + Future | `async(fn () => delay())` |
| `swoole-coroutine` | 1000 Swoole coroutine | `Coroutine::create()` + `Coroutine::sleep()` |
| `thread` | 64 işletim sistemi thread'i | `new parallel\Runtime()` + `usleep()` |
| `fork` | 64 process | `pcntl_fork()` + `usleep()` |

### Ölçülenler (görev başına, sunucu yeniden başlatıldıktan sonra ilk çalıştırma)

| Yöntem | PHP belleği | İşletim sistemi belleği | Not |
|---|---|---|---|
| fiber | 16,8 KB | 20,8 KB (RSS) | Her sunucuda aynı |
| amphp | 20,6 KB | 25,4 KB (RSS) | fiber + timer + Future |
| reactphp | 28,6 KB | 33,0 KB (RSS) | fiber + timer + promise |
| swoole-coroutine | **9,2 KB** | 27,0 KB (RSS) | C yığını PHP belleğinde görünmüyor |
| thread | 0,3 KB | **~630 KB** (RSS) | Her thread içinde boş bir PHP |
| fork | 0 KB | **~230 KB** (PSS) / ~10 MB (RSS) | Bkz. aşağıdaki fork notu |

### Ne gördük

- **Fiber ucuz: ~20 KB.** 1000 bekleyen görev ~20 MB. 10.000 görev bile 200 MB civarı.
- **Kütüphane fiber'ın üstüne bir şeyler ekliyor.** amphp +4 KB, ReactPHP +12 KB (timer + promise nesneleri).
- **Swoole coroutine'in PHP tarafı en hafif** (9 KB), ama RSS'te fiber'la aynı yerde. Swoole kendi C yığınını
  ayırıyor, bunu `memory_get_usage()` görmüyor. **Sadece PHP belleğine bakmak yanıltır.**
- **Thread fiber'dan ~30 kat pahalı.** Her `parallel\Runtime` içinde baştan kurulmuş bir PHP var.
  PHP belleği neredeyse sıfır görünüyor, çünkü o bellek thread'in kendi PHP'sinde.
  Thread sayısı 16'dan 82'ye çıktı (FrankenPHP'nin kendi thread'leri + 64).
- **Fork'ta RSS yalan söylüyor.** 64 çocuğun RSS toplamı ~640 MB görünüyor, PSS toplamı ~15 MB.
  Fork edilen çocuk ebeveynin bellek sayfalarını paylaşıyor (copy-on-write); RSS bu paylaşılan sayfaları
  her çocukta yeniden sayıyor. Gerçek maliyet PSS: çocuk başına ~230 KB.
  Ebeveyn ne kadar büyükse (kalıcı worker uzun süre çalıştıysa) çocuk o kadar pahalı. Aynı ölçümü
  yeniden başlatmadan önce yaptığımızda çocuk başına ~700 KB görmüştük.

---

## 6. Senaryo 3: CPU (2.000.000'a kadar asal, 4 işçi)

**Hedef:** İşi gerçekten birden fazla çekirdeğe yaymak. Burada async işe yaramıyor, çünkü
beklenecek bir şey yok.

### Yöntemler

| Yöntem | Kütüphane | İşçi nedir | Sonuç nasıl geri geliyor |
|---|---|---|---|
| `sync` | — | Aynı thread, sırayla | Doğrudan |
| `fiber` | — | Aynı thread, iç içe | `$fiber->getReturn()` |
| `fork` | **yok** | `pcntl_fork()` ile process kopyası | `stream_socket_pair()` üzerinden JSON |
| `parallel` | **yok** (ext-parallel) | Aynı process'te thread | `parallel\Future->value()` |
| `amphp-thread` | amphp/parallel | Thread (altta ext-parallel) | `Amp\Future`, serialize |
| `amphp-process` | amphp/parallel | `proc_open` ile yeni php | `Amp\Future`, serialize |
| `spatie-async` | spatie/async | Yeni php process'i | `then()` callback'i |
| `symfony-process` | symfony/process | `bin/console app:count-primes` | stdout'tan JSON |

### Ölçülenler (PHP-FPM ve FrankenPHP)

| Yöntem | Sunucu | Süre | Toplam CPU | Çekirdek |
|---|---|---|---|---|
| sync | php-fpm | 1243 ms | 1241 ms | 1,00× |
| sync | frankenphp | 1495 ms | 1498 ms | 1,00× |
| fiber | php-fpm | 1248 ms | 1246 ms | 1,00× |
| fork | php-fpm | **320 ms** | 1275 ms | 3,98× |
| parallel | frankenphp | 381 ms | 1515 ms | 3,98× |
| amphp-thread | frankenphp | 387 ms | 1526 ms | 3,94× |
| amphp-process | php-fpm | 438 ms | 1335 ms | 3,05× * |
| spatie-async | php-fpm | 354 ms | 1402 ms | 3,95× |
| symfony-process | php-fpm | 407 ms | 1598 ms | 3,97× |

\* amphp-process'te işçiler kendi açılışlarını saymıyor, gerçek oran daha yüksek (bkz. bölüm 3).

### Ne gördük

- **Fiber CPU işinde hiçbir şey kazandırmıyor.** Sync ile aynı süre, aynı CPU, 1 çekirdek. Zaman çizelgesinde
  4 parça birlikte başlayıp birlikte bitiyor gibi görünüyor ama hepsi aynı çekirdekte sırayla ilerliyor.
- **Gerçek paralellik ~4 kat hız veriyor** (1243 → 320 ms). Toplam CPU neredeyse değişmiyor: aynı iş,
  sadece aynı anda dört yerde yapılıyor.
- **Toplam CPU'daki fark açılış maliyeti.** Sync 1241 ms; aynı iş:
  - fork ile 1275 ms (+34): process kopyalamak ucuz
  - spatie ile 1402 ms (+160): yeni php açılıyor, closure serialize ediliyor
  - symfony-process ile 1598 ms (+355): her işçi Symfony kernel'ini baştan kuruyor, ~90 ms/işçi.
    Zaman çizelgesinde işçilerin ~95 ms geç başladığı görülüyor.
- **ZTS'nin bedeli:** FrankenPHP'de aynı tek çekirdekli iş ~%20 yavaş (1495 ms'e karşı 1243 ms).
  Thread güvenli PHP'de global değişkenlere erişim bir dolaylamadan geçiyor.
- **Thread'de pid aynı, tid farklı; process'te pid farklı.** İşçiler tablosunda doğrudan görünüyor.

---

## 7. Hangi yöntem nerede çalışıyor

| | php-fpm | frankenphp | franken-worker | roadrunner | swoole |
|---|---|---|---|---|---|
| fiber, reactphp, amphp, guzzle, curl-multi | ✓ | ✓ | ✓ | ✓ | ✓ |
| swoole-coroutine | — | — | — | — | ✓ |
| thread / parallel / amphp-thread | — ¹ | ✓ | ✓ | — ¹ | — ¹ |
| fork | ✓ | — ² | — ² | ✓ | — ³ |
| amphp-process, symfony-process | ✓ | ✓ | ✓ | ✓ | ✓ |
| spatie-async | ✓ | — ⁴ | — ⁴ | ✓ | — ³ |

1. ext-parallel sadece ZTS (thread-safe) PHP'de derleniyor. Burada sadece FrankenPHP imajı ZTS.
2. FrankenPHP içinde Go runtime ve bir sürü thread var. `fork()` sadece çağıran thread'i kopyalıyor,
   Go yarım kalıyor.
3. Swoole worker'ında `pcntl_waitpid()` kapalı. Çocuklar toplanamıyor, spatie timeout'a kadar askıda kalıyor.
4. **spatie FrankenPHP'yi çökertiyor.** `pcntl_async_signals()` açıp process genelinde SIGCHLD handler kuruyor.
   Sinyal başka bir thread'e (ping'e bakan PHP thread'i ya da Go) düşünce handler yanlış yerde çalışıyor.
   Denememizde arkada başka istekler varken 3 çalıştırmadan birinde exit 139 (segfault).

---

## 8. Yolda yakaladığımız tuzaklar

| Tuzak | Belirti | Çözüm |
|---|---|---|
| Web sunucusunda fork edilen çocuk `exit()` ile çıkıyor | FPM'de çocuk FastCGI soketine, RoadRunner'da pipe'a yazıyor | Çocuk kendini `SIGKILL` ile öldürüyor (`Lab/ForkGuard`) |
| Swoole coroutine içinde exception | Dışarı çıkmıyor, worker düşüyor | Coroutine içinde yakala, `wait()`'ten sonra fırlat |
| Swoole `Client::get()` hata verince | Exception yok, boş body ile devam | `statusCode` kontrolü |
| Symfony HttpClient aynı host'a 6 bağlantı | 10 istek 2 tura bölünüyor | `max_host_connections: 50` |
| FrankenPHP/FPM'de `PHP_BINARY` | CLI php değil (boş ya da php-fpm) | `PhpExecutableFinder` |
| spatie, `pcntl` yoksa | Sessizce senkron çalışıyor | `Pool::isSupported()` kontrolü |
| amphp çocukları geç topluyor | `getrusage` çocuk CPU'sunu görmüyor | İşçinin kendi bildirdiği CPU |
| Kalıcı worker'da tepe RSS | Önceki isteklerin tepesi görünüyor | `/proc/self/clear_refs` |
| Swoole io_uring ile derlenince | Docker'da worker düşüyor | `IPE_SWOOLE_WITHOUT_IOURING=1` |
| Boş `notes` dizisi | JSON'da `{}` değil `[]` | `?: new \stdClass()` |

---

## 9. Kısaca: ne zaman ne

| İhtiyaç | Öneri | Neden |
|---|---|---|
| Symfony'de birkaç dış servisi aynı anda çağırmak | **Symfony HttpClient** (`request()` + `stream()`) | Ek paket yok, CPU ve bellek düşük |
| Çok sayıda HTTP isteği, eşzamanlılık sınırı | **Guzzle Pool** | Olgun, tanıdık |
| HTTP dışında da async (soket, DB, timer) | **amphp** ya da **ReactPHP** | Fiber tabanlı, kod düz okunuyor |
| Binlerce eşzamanlı bekleyen bağlantı (websocket, long-poll) | **Swoole** | Bekleyen istek worker'ı meşgul etmiyor |
| CPU işini çekirdeklere yaymak, NTS sunucu | **fork** ya da **symfony/process** | fork en ucuz, process en şeffaf |
| CPU işini çekirdeklere yaymak, FrankenPHP | **amphp/parallel (thread)** | Tek process içinde, fork kullanılamıyor |
| Ağır işi istekten tamamen ayırmak | **Messenger + kuyruk** (bu projede ölçülmedi) | Kullanıcı hiç beklemiyor |
| Web isteği içinde spatie/async | **Kaçının** (en azından FrankenPHP'de) | Sinyal handler'ı process geneli |

---

## 10. Çalıştırma

```bash
./start.sh            # kur, başlat, her sunucuyu kontrol et
./start.sh status     # hangi container kaç kez çöktü, neden
./start.sh watch      # çökmeleri canlı izle
./start.sh reload     # kod değişti
```

Panel: http://localhost:8280. Ayrıntılar için `README.md`.
