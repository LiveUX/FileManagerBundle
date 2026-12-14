# 15 — 无弹窗 Dropzone 组件与多租户用户目录隔离 (`user_scope`)

> **引入版本：** `v0.3.0`（`<twig:LiveUX:FileManager:Dropzone />` 与 `user_scope`）

本新手入门指南分步介绍 **`v0.3.0`** 新增的两大核心能力：
1. 自动将每位已登录的 Symfony 用户锁定在其专属私有子目录中（**`user_scope`**），而管理员（`ROLE_ADMIN`）可从根目录查看所有用户目录。
2. 将轻量级、无弹窗的 **`<twig:LiveUX:FileManager:Dropzone />`** 直接嵌入表单与 Symfony UX LiveComponent 中，无需打开文件夹树或 `<dialog>` 弹窗，并支持 **“我的文件”** 一键复用已上传文件。

<p align="center">
  <img src="../images/dropzone-showcase.png" alt="LiveUX FileManagerBundle v0.3.0 — Modal-less Dropzone Component (Light & Dark Mode)" width="100%">
</p>

---

## 步骤 1：在配置中启用 `user_scope`

打开 `config/packages/liveux_file_manager.yaml`：

```yaml
liveux_file_manager:
    volumes:
        prints:
            label: '客户印制文件'
            driver: LocalFileSystem # 或 AwsS3 (MinIO / Cloudflare R2 / Backblaze B2)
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
                bypass_roles: ['ROLE_ADMIN'] # 管理员绕过隔离并查看完整根目录
                allow_anonymous: false       # 未登录用户默认返回 403
```

---

## 步骤 2：在 Twig 中嵌入 `<twig:LiveUX:FileManager:Dropzone />`

无需手动引入 JS/CSS — Symfony UX `autoimport` 会按需懒加载 `dropzone_controller.js`（`6.4 KB` gzip）与 `dropzone.css`（`1.7 KB` gzip）：

```twig
<form method="post" action="{{ path('order_save_artwork') }}">
    <twig:LiveUX:FileManager:Dropzone
        profile="customer_prints"
        name="box_logo"
        id="box_logo"
        :showLibrary="true"
        :multiple="false"
        libraryLabel="我保存的 Logo"
    />
    <button type="submit">保存</button>
</form>
```

---

## 步骤 3：JavaScript 与 LiveComponent 事件

每次上传或选择都会自动同步隐藏的 `<input>`（触发原生 `input` + `change` 事件），并派发冒泡事件 `liveux-fm:dropzone-select`：

```javascript
document.addEventListener('liveux-fm:dropzone-select', (event) => {
    const { value, values, item, items, name, source } = event.detail;
    console.log({ name, value, source, thumb: item?.thumbUrl });
});
```

---

## 步骤 4：管理员全局视图 (`ROLE_ADMIN`)

```twig
<twig:LiveUX:FileManager:Browser profile="customer_prints" height="700px" />
```

---

## Dropzone 样式变体 (`variant`) 与自定义设计

<p align="center">
  <img src="../images/dropzone-variants.png" alt="LiveUX FileManagerBundle — 5 Dropzone Variants (default, compact, minimal, card, avatar)" width="100%">
</p>

- **5 种内置变体：** `variant="default" | "compact" | "minimal" | "card" | "avatar"`（例如 `<twig:LiveUX:FileManager:Dropzone profile="customer_prints" variant="minimal" name="logo" />`）。
- **自定义外观：** 通过 `class` 覆盖 CSS 变量（`--liveux-fm-dz-bg`、`--liveux-fm-dz-primary`、`--liveux-fm-dz-border`、`--liveux-fm-dz-radius`），或在 `templates/bundles/FileManagerBundle/components/Dropzone.html.twig` 中重写模板并保留 `data-controller` 与 Stimulus targets（`input`、`dropArea`、`fileInput`、`progressBox`、`selectedList`、`libraryGrid`）。
- **提交时延迟上传与安全回滚 (`v0.3.5`)：** 设置 `:autoUpload="false"` 可在本地队列中暂存文件（选择时 `0` 字节上传）并提供本地预览，支持自动拦截 `<form>` 提交或手动调用 `uploadPending()` / `rollbackSessionUploads()`（一次性 HMAC 令牌），以及通过 `UploadRollbackService::deleteByProfilePath()` 执行跨存储驱动的 PHP 物理删除。
