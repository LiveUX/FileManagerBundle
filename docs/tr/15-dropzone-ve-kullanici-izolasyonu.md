# 15 — Modal Açmayan Dropzone Bileşeni & Kullanıcı Bazlı Klasör İzolasyonu (`user_scope`)

> **Eklenen Sürüm:** `v0.3.0` (`<twig:LiveUX:FileManager:Dropzone />` ve `user_scope`) · `v0.3.5` (Submit'te Atomik Yükleme `:autoUpload="false"` & İmzalı Rollback)

Bu rehber, **daha önce hiç FileManagerBundle kullanmamış** bir geliştiricinin bile 5 dakika içinde:
1. Her müşteriyi/üyeyi **kendi özel klasörüne** kilitlemesini (`user_scope`),
2. Sayfa içinde **modal/klasör ağacı açmadan** sürükle-bırak dosya yükleyip **"Kayıtlı Dosyalarım"** sekmesinden tek tıkla seçebilen hafif `<twig:LiveUX:FileManager:Dropzone />` bileşenini kurmasını adım adım anlatır.

<p align="center">
  <img src="../images/dropzone-showcase.png" alt="LiveUX FileManagerBundle v0.3.0 — Modal Açmayan Dropzone Bileşeni (Açık & Koyu Tema)" width="100%">
</p>

---

## Bu İki Özellik Ne İşe Yarar? (Gerçek Hayat Senaryosu)

Diyelim ki bir **B2B baskı / promosyon e-ticaret** siteniz var. Müşteriler aynı ürün için 3 farklı baskı alanına (Kutu, Termos, Kalem) kendi şirket logolarını yükleyecek:

- **`user_scope` olmadan:** Herkes aynı klasöre yükler, müşteri başka müşterinin logosunu görebilir veya path traversal ile erişmeye çalışabilir.
- **`user_scope` ile:** `ID = 42` olan müşteri otomatik olarak `uyeler/uye-42/` klasörüne kilitlenir. Başka bir üyenin dosyasını **asla** göremez, indiremez, silemez. Ama `ROLE_ADMIN` rolündeki yöneticiniz normal `<twig:LiveUX:FileManager:Browser />` ekranından tüm üyelerin klasörlerini (`uye-42`, `uye-99`...) kökten görebilir.
- **`<twig:LiveUX:FileManager:Dropzone />` ile:** Müşteriye kocaman bir dosya yöneticisi modalı açmak yerine, doğrudan formun içine şık bir sürükle-bırak kutusu koyarsınız. Müşteri logosunu bir kez yükler; Kutu, Termos ve Kalem alanlarında **"Kayıtlı Logolarım"** sekmesinden tekrar yüklemeden **tek tıkla** seçer!

---

## Adım 1: Profili ve `user_scope` İzolasyonunu Tanımlayın

`config/packages/liveux_file_manager.yaml` dosyanızı açın ve aşağıdaki gibi bir hacim (volume) + profil tanımlayın:

```yaml
liveux_file_manager:
    volumes:
        baski:
            label: 'Müşteri Baskı Dosyaları'
            driver: LocalFileSystem # veya AwsS3 (MinIO / R2 / Backblaze B2)
            path: '%kernel.project_dir%/public/uploads/baski'
            url_prefix: '/uploads/baski'

    profiles:
        uye_baski:
            volumes: ['baski']
            upload_allow: ['image/png', 'image/jpeg', 'image/svg+xml', 'application/pdf']
            upload_max_size: '15M'
            storage_quota: '250M'
            naming:
                slugger: true
            security:
                sanitize_svg: true
                csrf_protection: true
                voter_enabled: true
            user_scope:
                enabled: true             # Kullanıcı izolasyonunu açar
                prefix: 'uyeler'          # Kök altındaki üst klasör (opsiyonel)
                segment_prefix: 'uye-'    # Klasör adı öneki => uyeler/uye-42/
                strategy: 'id'            # 'id' | 'identifier' | 'hash'
                bypass_roles: ['ROLE_ADMIN'] # Bu roller izolasyonu aşar ve tüm kök klasörü görür
                allow_anonymous: false    # Giriş yapmayanlar 403 alır (güvenli varsayılan)
```

### `user_scope` Ayarlarının Anlamı

| Ayar | Varsayılan | Ne İşe Yarar? |
| :--- | :--- | :--- |
| `enabled` | `false` | `true` yapıldığında giriş yapan kullanıcı kendi alt klasörüne kilitlenir. |
| `prefix` | `''` | Tüm kullanıcı klasörlerinin toplanacağı üst klasör (örn. `'uyeler'` → `uyeler/42/`). |
| `segment_prefix` | `''` | Kullanıcı klasörünün başına eklenen önek (örn. `'uye-'` → `uyeler/uye-42/`). |
| `strategy` | `'id'` | Klasör adının nasıl üretileceği:<br>• `'id'`: Kullanıcının `$user->getId()` değeri (`42`)<br>• `'identifier'`: Kullanıcının e-posta/kullanıcı adı güvenli formatta (`ali_firma_com--h-...`)<br>• `'hash'`: Tahmin edilemez deterministik hash (`u-73475cb4...`) |
| `bypass_roles` | `['ROLE_ADMIN']` | Bu rollerden birine sahip kullanıcı (örn. yönetici) kısıtlanmaz; tüm kullanıcı klasörlerini görür. |
| `allow_anonymous` | `false` | `false` iken giriş yapmamış ziyaretçiler `403` alır. `true` yapılırsa `'guest'` klasörüne yönlendirilir. |

> **Bulut Depolama Desteği:** `user_scope` yalnızca yerel diskte değil; **AWS S3, MinIO, Cloudflare R2, Backblaze B2** (`driver_options.prefix`) ve özel **Flysystem servislerinde** (`PrefixedFilesystemOperator`) birebir aynı güvenlik seviyesiyle çalışır.

---

## Adım 2: Sayfaya `<twig:LiveUX:FileManager:Dropzone />` Yerleştirin

Artık herhangi bir Twig şablonuna, normal HTML `<form>` içine veya **Symfony UX LiveComponent** içine tek satırla ekleyebilirsiniz. **Ekstra JS/CSS import etmenize gerek yoktur** — AssetMapper ve Webpack Encore'da otomatik tembel (lazy) olarak yüklenir.

```twig
<form method="post" action="{{ path('siparis_baski_kaydet') }}">
    <label for="baski_kutu">Kutu Baskı Logosu</label>
    <twig:LiveUX:FileManager:Dropzone
        profile="uye_baski"
        name="baski_kutu"
        id="baski_kutu"
        :showLibrary="true"
        :multiple="false"
        libraryLabel="Kayıtlı Logolarım"
    />

    <label for="baski_termos">Termos Baskı Logosu</label>
    <twig:LiveUX:FileManager:Dropzone
        profile="uye_baski"
        name="baski_termos"
        id="baski_termos"
        :showLibrary="true"
        :multiple="false"
        libraryLabel="Kayıtlı Logolarım"
    />

    <button type="submit">Siparişi Kaydet</button>
</form>
```

Form gönderildiğinde (`POST`), `baski_kutu` ve `baski_termos` alanlarında seçilen veya yüklenen dosyanın temiz göreceli yolu (örn. `sirket-logosu.svg`) sunucuya ulaşır.

---

## Adım 3: Tüm Bileşen Özellikleri (Props)

| Prop | Tip | Varsayılan | Açıklama |
| :--- | :--- | :--- | :--- |
| `profile` | `string` | `'default'` | `liveux_file_manager.yaml` içinde tanımlı profil adı. |
| `volume` | `?string` | `null` | Profildeki belirli bir hacmi seçmek için (boşsa ilk hacim). |
| `path` | `string` | `''` | Profil/kullanıcı kökü içinde alt klasör (örn. `'logolar'`). |
| `name` | `string` | `''` | Hidden `<input>` elementinin `name` özelliği. |
| `id` | `?string` | otomatik | Hidden `<input>` elementinin `id` özelliği. |
| `value` | `string\|array\|null` | `null` | Mevcut/başlangıç dosya yolu (düzenleme formları için). |
| `multiple` | `bool` | `false` | `true` ise birden fazla dosya yüklenip/seçilebilir (hidden input JSON dizi tutar). |
| `maxFiles` | `int` | `0` | `multiple: true` iken en fazla kaç dosya seçilebileceği (`0` = sınırsız). |
| `showLibrary` | `bool` | `false` | `true` ise kullanıcının kendi klasöründeki önceki dosyalar sekme olarak listelenir. |
| `autoUpload` | `bool` | `true` | *(v0.3.5)* `false` yapıldığında dosyalar form gönderilene veya `uploadPending()` çağrılana kadar yerel kuyrukta bekler (**0 byte** yüklenir). |
| `returnType` | `string` | `'path'` | Hidden input'a yazılacak değer formatı: `'path'` \| `'url'` \| `'json'`. |
| `variant` | `string` | `'default'` | Hazır görünüm çeşidi: `'default'` \| `'compact'` \| `'minimal'` \| `'card'` \| `'avatar'`. |
| `label` | `?string` | `null` | Sürükle-bırak alanındaki özel başlık metni. |
| `libraryLabel` | `?string` | `null` | Kütüphane sekmesinin özel adı (örn. `"Kayıtlı Logolarım"`). |
| `theme` | `?string` | profil teması | Tema adı (`shadcn`, `tailwind`, `bootstrap5` vb.). |
| `colorScheme` | `?string` | `'auto'` | `'auto'` \| `'light'` \| `'dark'`. |
| `locale` | `?string` | profil dili | Arayüz dili (`tr`, `en`, `de`, `ar` vb.). |
| `disabled` | `bool` | `false` | Alanı tamamen devre dışı bırakır. |
| `readonly` | `bool` | `false` | Değişikliği engeller ama mevcut değeri form POST'unda korur. |
| `class` | `string` | `''` | Kök elemana eklenecek özel CSS sınıfları. |

---

## Dropzone Çeşitleri (`variant` Seçenekleri)

Sayfanızın tasarımına ve alan genişliğine göre **5 hazır varyanttan** birini tek parametreyle seçebilirsiniz:

<p align="center">
  <img src="../images/dropzone-variants.png" alt="LiveUX FileManagerBundle — 5 Dropzone Varyantı (default, compact, minimal, card, avatar)" width="100%">
</p>

| Varyant | Ne Zaman Kullanılır? | Örnek Twig Kullanımı |
| :--- | :--- | :--- |
| **`default`** | Standart form alanı + sekmeli "Kayıtlı Dosyalarım" | `<twig:LiveUX:FileManager:Dropzone profile="uye_baski" variant="default" :showLibrary="true" name="dosya" />` |
| **`compact`** | Dar kolonlar ve çoklu baskı alanları (tek satır yatay bar) | `<twig:LiveUX:FileManager:Dropzone profile="uye_baski" variant="compact" name="kalem_logo" />` |
| **`minimal`** | Çerçevesiz, ultra sade satır içi yükleyici (tablo hücresi / mobil form) | `<twig:LiveUX:FileManager:Dropzone profile="uye_baski" variant="minimal" name="ek_dosya" />` |
| **`card`** | Büyük görsel önizleme kartı (kapak fotoğrafı / ürün baskı görseli) | `<twig:LiveUX:FileManager:Dropzone profile="uye_baski" variant="card" :showLibrary="true" name="kapak" />` |
| **`avatar`** | Dairesel profil fotoğrafı veya marka logosu yükleyici | `<twig:LiveUX:FileManager:Dropzone profile="uye_baski" variant="avatar" name="firma_logo" />` |

---

## Kendi Özel Dropzone Tasarımınızı Nasıl Yaparsınız? (3 Seviye)

Hazır varyantlar yerine tamamen kendi marka kimliğinize uygun bir tasarım yapmak için **3 farklı seviye** sunulur:

### Seviye 1: CSS Değişkenleri ile Hızlı Özelleştirme (En Kolay)
Bileşene kendi `class` değerinizi verip `--liveux-fm-dz-*` değişkenlerini ezerek renkleri, köşeleri ve çerçeveyi 5 satır CSS ile değiştirebilirsiniz:

```twig
<twig:LiveUX:FileManager:Dropzone profile="uye_baski" class="benim-dropzone" name="logo" />
```

```css
.benim-dropzone {
    --liveux-fm-dz-bg: #f8fafc;
    --liveux-fm-dz-border: #cbd5e1;
    --liveux-fm-dz-primary: #2563eb;
    --liveux-fm-dz-primary-fg: #ffffff;
    --liveux-fm-dz-radius: 1rem;
}
```

### Seviye 2: Twig Şablonunu Ezme (Template Override)
Symfony'nin standart bundle şablon ezme mekanizmasıyla kendi HTML yapınızı oluşturabilirsiniz:

1. `templates/bundles/FileManagerBundle/components/Dropzone.html.twig` dosyasını oluşturun.
2. Bundle içindeki `templates/components/Dropzone.html.twig` dosyasını kopyalayın ve Tailwind, Bootstrap veya kendi HTML/CSS sınıflarınızla dilediğiniz gibi düzenleyin.
3. Yalnızca `data-controller`, `data-action` ve `data-liveux--file-manager-bundle--dropzone-target` özniteliklerini korumanız yeterlidir — tüm yükleme, S3 presign, progress bar ve kütüphane mantığı otomatik çalışmaya devam eder.

### Seviye 3: Headless (Sıfırdan %100 Özel HTML + Hazır Stimulus Motoru)
Kendi şablonunuzda doğrudan Stimulus controller'ı (`liveux--file-manager-bundle--dropzone`) bağlayarak yalnızca ihtiyacınız olan hedefleri (`target`) koyabilirsiniz:

| Zorunlu / Opsiyonel Target | Görevi |
| :--- | :--- |
| `input` *(Zorunlu)* | Seçilen/yüklenen dosya yolunu tutan `<input type="hidden">` |
| `dropArea` & `fileInput` *(Zorunlu)* | Sürükle-bırak bölgesi ve gizli `<input type="file">` |
| `progressBox`, `progressBar`, `progressPct`, `progressName` *(Opsiyonel)* | `%0–100` canlı yükleme çubuğu |
| `selectedList` *(Opsiyonel)* | Seçili dosyaların önizleme/kaldırma listesi |
| `libraryPanel`, `libraryGrid`, `libraryCount` *(Opsiyonel)* | `showLibrary: true` için kullanıcının önceki dosyaları |
| `alert` *(Opsiyonel)* | Hata mesajı (boyut aşımı, izin verilmeyen dosya türü vb.) |

---

## Adım 4: Submit'te Atomik Yükleme (`autoUpload: false`) & Hata Kurtarma / Rollback (`v0.3.5`)

Varsayılan olarak (`autoUpload: true`) Dropzone seçilen dosyayı hemen yükler. Kullanıcı formu göndermeden vazgeçtiğinde veya veritabanı kaydı hata verdiğinde depolamada **sahipsiz (orphan) dosya kalmaması** için `:autoUpload="false"` kullanabilirsiniz (ör. sipariş dekont bildirimi):

```twig
<form method="post" action="{{ path('odeme_dekont_kaydet') }}">
    <twig:LiveUX:FileManager:Dropzone
        profile="uye_dekont"
        name="dekont_dosyalari"
        :multiple="true"
        :maxFiles="3"
        :autoUpload="false"
    />

    <button type="submit">Ödeme Bildirimini Gönder</button>
</form>
```

### Otomatik Çalışma Akışı
1. **Seçim anında 0 byte yükleme:** Dosya bırakıldığında MIME/uzantı/boyut/adet kontrolleri anında çalışır, görseller için `URL.createObjectURL()` yerel önizlemesi ve **"Gönderilmeyi bekliyor"** etiketi gösterilir. Dosya `×` ile çıkarıldığında, form sıfırlandığında veya sayfadan çıkıldığında tüm `blob:` bellekleri otomatik temizlenir.
2. **Otomatik `<form>` submit yakalama:** Kullanıcı Gönder'e bastığında bekleyen dosyalar XHR / Chunk / Direct S3-R2 motoruyla sırayla yüklenir, hidden `<input>` doldurulur ve form `form.requestSubmit()` ile gönderilir (aynı formda birden fazla Dropzone varsa hepsini otomatik zincirler).
3. **Yarıda hata durumunda tekrar deneme (Idempotent Retry):** 3 dosyadan 1 ve 2 yüklendikten sonra 3.'de hata çıkarsa, ilk ikisi **"✓ Yüklendi"** olarak kalır; kullanıcı 3.'yü düzeltip veya çıkarıp tekrar gönderdiğinde ilk iki dosya baştan yüklenmez.

### Özel AJAX / Stimulus Formları & Rollback (`uploadPending` + `rollbackSessionUploads`)
Kendi AJAX/Stimulus akışınız varsa Dropzone (veya `<form>`) üzerine `data-fm-manual-submit` ekleyin:

```javascript
// Gönder butonunu kuyruk durumuna göre aktif/pasif yönetin
dropzoneEl.addEventListener('liveux-fm:dropzone-queue-change', (e) => {
    submitBtn.disabled = !e.detail.canSubmit;
});

const dz = application.getControllerForElementAndIdentifier(
    dropzoneEl,
    'liveux--file-manager-bundle--dropzone',
);

const upload = await dz.uploadPending();
if (!upload.ok) {
    return;
}

const res = await fetch('/api/dekont', {
    method: 'POST',
    body: JSON.stringify({ files: upload.items.map((i) => i.path) }),
});

if (!res.ok) {
    // DB kaydı başarısız — tek kullanımlık imzalı HMAC rollbackToken ile
    // ROLE_USER'a genel silme yetkisi vermeden yalnızca yeni yüklenenleri sil!
    await dz.rollbackSessionUploads();
}
```

### Host Uygulama İçin PHP Fiziksel Silme Servisi (`deleteByProfilePath`)
Müşteri onay öncesi bekleyen dekontunu silerken veya backend `try/catch` bloğunda rollback yaparken Local / AWS S3 / R2 / MinIO / Backblaze B2 bağımsız fiziksel silme için:

```php
use LiveUX\FileManagerBundle\Service\UploadRollbackService;

// FileOperationsService::deleteByProfilePath() üzerinden de çağrılabilir
$deleted = $uploadRollbackService->deleteByProfilePath(
    profileName: 'uye_dekont',
    relativePath: $dekont->getDosyaYolu(),
);
```

---

## Adım 5: JavaScript & Symfony UX LiveComponent Entegrasyonu

### A) Custom Event Dinleme (`liveux-fm:dropzone-select`)
Dosya yüklendiğinde, kütüphaneden seçildiğinde veya kaldırıldığında bileşen `liveux-fm:dropzone-select` olayını yukarı doğru (bubbling) yayınlar:

```javascript
document.addEventListener('liveux-fm:dropzone-select', (event) => {
    const { value, values, item, items, name, source } = event.detail;
    console.log('Alan:', name);       // "baski_kutu"
    console.log('Değer:', value);     // "sirket-logosu.svg"
    console.log('Kaynak:', source);   // "upload" | "library" | "remove" | "clear"
    console.log('Önizleme:', item?.thumbUrl);
});
```

### B) Symfony UX LiveComponent İçinde Kullanım
Hidden `<input>` her değişiklikte yerel `input` ve `change` event'lerini tetiklediği için LiveComponent ile doğrudan çalışır. `liveux-fm:dropzone-select` olayını kendi Stimulus controller'ınızda yakalayıp `LiveAction` çağırabilir veya `<input>` değerini form gönderiminde doğrudan okuyabilirsiniz:

```twig
<div {{ attributes }}>
    <twig:LiveUX:FileManager:Dropzone
        profile="uye_baski"
        :showLibrary="true"
        name="logoPath"
        :value="this.logoPath"
        data-action="liveux-fm:dropzone-select->baski-form#onLogoSelected"
    />
</div>
```

---

## Adım 5: Admin Panelinde Tüm Üyelerin Dosyalarını Görme

`ROLE_ADMIN` rolündeki bir yönetici aynı `uye_baski` profilini normal `<twig:LiveUX:FileManager:Browser />` bileşeniyle açtığında, `bypass_roles: ['ROLE_ADMIN']` sayesinde **tüm üyelerin klasörlerini** (`uyeler/uye-42/`, `uyeler/uye-99/`...) tek ekrandan yönetebilir:

```twig
{# Sadece ROLE_ADMIN erişimli yönetim sayfasında #}
<twig:LiveUX:FileManager:Browser profile="uye_baski" height="700px" />
```

---

## Sıkça Sorulan Sorular

- **S3 / MinIO / R2 kullanıyorum, Dropzone direkt S3'e yükler mi?**
  Evet! Profilde `direct_upload.enabled: true` ise Dropzone otomatik olarak imzalı (presigned) tekli PUT veya parçalı (multipart) yükleme yapar, `%0–100` ilerleme gösterir; CORS veya ağ hatası olursa (`fallback_to_server: true`) kesintisiz olarak sunucu yüklemesine geri düşer.
- **Giriş yapmamış bir ziyaretçi `user_scope` aktif bir Dropzone sayfasını açarsa sayfa 500 hatası verir mi?**
  Hayır. `DropzoneComponent` SSR sırasında `AccessDeniedException` hatasını nazikçe yakalar ve kullanıcıya *"Dosya yüklemek veya seçmek için giriş yapın."* uyarısı gösterir; API uç noktaları ise `403 Forbidden` döner.
