# 15 — مكوّن Dropzone بدون نافذة منبثقة وعزل مجلدات المستخدمين (`user_scope`)

> **أُضيف في الإصدار:** `v0.3.0` (`<twig:LiveUX:FileManager:Dropzone />` و `user_scope`)

يشرح هذا الدليل المبسط خطوة بخطوة ميزتين أساسيتين أُضيفتا في **`v0.3.0`**:
1. قفل كل مستخدم مسجل دخوله في Symfony داخل مجلده الفرعي الخاص (**`user_scope`**)، مع السماح للمسؤولين (`ROLE_ADMIN`) بتصفح مجلدات جميع المستخدمين من الجذر.
2. تضمين مكوّن السحب والإفلات الخفيف **`<twig:LiveUX:FileManager:Dropzone />`** مباشرة داخل النماذج وSymfony UX LiveComponents بدون فتح شجرة مجلدات أو نافذة `<dialog>` — مع تبويب **"ملفاتي"** للاختيار بنقرة واحدة.

<p align="center">
  <img src="../images/dropzone-showcase.png" alt="LiveUX FileManagerBundle v0.3.0 — Modal-less Dropzone Component (Light & Dark Mode)" width="100%">
</p>

---

## الخطوة 1: إعداد الملف الشخصي مع `user_scope`

افتح `config/packages/liveux_file_manager.yaml`:

```yaml
liveux_file_manager:
    volumes:
        prints:
            label: 'ملفات الطباعة للعملاء'
            driver: LocalFileSystem # أو AwsS3 (MinIO / Cloudflare R2 / Backblaze B2)
            path: '%kernel.project_dir%/public/uploads/prints'
            url_prefix: '/uploads/prints'

    profiles:
        customer_prints:
            volumes: ['prints']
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
                enabled: true
                prefix: 'customers'
                segment_prefix: 'user-'      # => customers/user-42/
                strategy: 'id'               # 'id' | 'identifier' | 'hash'
                bypass_roles: ['ROLE_ADMIN'] # يتجاوز المسؤولون العزل ويرون الجذر بالكامل
                allow_anonymous: false       # يرفض الزوار غير المسجلين برمز 403
```

---

## الخطوة 2: تضمين `<twig:LiveUX:FileManager:Dropzone />` في Twig

لا حاجة لاستيراد أي ملفات JS أو CSS يدوياً — يتم التحميل الكسول (lazy) تلقائياً عبر Symfony UX `autoimport` (`6.4 KB` gzip JS و`1.7 KB` gzip CSS):

```twig
<form method="post" action="{{ path('order_save_artwork') }}">
    <twig:LiveUX:FileManager:Dropzone
        profile="customer_prints"
        name="box_logo"
        id="box_logo"
        :showLibrary="true"
        :multiple="false"
        libraryLabel="شعاراتي المحفوظة"
    />
    <button type="submit">حفظ</button>
</form>
```

---

## الخطوة 3: الاستماع لحدث الاختيار والرفع في JavaScript

يقوم المكوّن بتحديث `<input type="hidden">` تلقائياً (مع إطلاق `input` و `change` لدعم LiveComponent) وإرسال حدث `liveux-fm:dropzone-select`:

```javascript
document.addEventListener('liveux-fm:dropzone-select', (event) => {
    const { value, values, item, items, name, source } = event.detail;
    console.log({ name, value, source, thumb: item?.thumbUrl });
});
```

---

## الخطوة 4: عرض ملفات جميع المستخدمين للمسؤول (`ROLE_ADMIN`)

```twig
<twig:LiveUX:FileManager:Browser profile="customer_prints" height="700px" />
```

---

## أشكال Dropzone (`variant`) والتخصيص الكامل

<p align="center">
  <img src="../images/dropzone-variants.png" alt="LiveUX FileManagerBundle — 5 Dropzone Variants (default, compact, minimal, card, avatar)" width="100%">
</p>

- **5 أشكال جاهزة:** `variant="default" | "compact" | "minimal" | "card" | "avatar"` (مثال: `<twig:LiveUX:FileManager:Dropzone profile="customer_prints" variant="minimal" name="logo" />`).
- **تخصيص التصميم:** عدّل متغيرات CSS (`--liveux-fm-dz-bg`, `--liveux-fm-dz-primary`, `--liveux-fm-dz-border`, `--liveux-fm-dz-radius`) عبر `class`، أو تجاوز القالب في `templates/bundles/FileManagerBundle/components/Dropzone.html.twig` مع الحفاظ على `data-controller` وأهداف Stimulus (`input`, `dropArea`, `fileInput`, `progressBox`, `selectedList`, `libraryGrid`).
- **الرفع المؤجل عند الإرسال والتراجع الآمن (`v0.3.5`):** استخدم `:autoUpload="false"` لتخزين الملفات في قائمة انتظار محلية (`0` بايت عند الاختيار) مع معاينات محلية، والاعتراض التلقائي لإرسال `<form>` أو استدعاء `uploadPending()` و`rollbackSessionUploads()` (رموز HMAC لمرة واحدة)، وحذف فعلي مستقل عن المحرك عبر `UploadRollbackService::deleteByProfilePath()`.
