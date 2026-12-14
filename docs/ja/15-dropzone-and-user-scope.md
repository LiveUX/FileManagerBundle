# 15 — モーダル不要の Dropzone コンポーネント & ユーザー別フォルダ分離 (`user_scope`)

> **導入バージョン:** `v0.3.0` (`<twig:LiveUX:FileManager:Dropzone />` および `user_scope`)

この初心者向けガイドでは、**`v0.3.0`** で追加された 2 つの主要機能をステップごとに解説します：
1. ログイン中の Symfony ユーザーを自動的に専用サブフォルダへ隔離する (**`user_scope`**)。管理者 (`ROLE_ADMIN`) はルートから全ユーザーのフォルダを閲覧可能。
2. モーダルやフォルダツリーを開かずにフォームや Symfony UX LiveComponent へ直接埋め込める軽量な **`<twig:LiveUX:FileManager:Dropzone />`** — ワンクリックで過去ファイルを選べる「マイファイル」タブ付き。

<p align="center">
  <img src="../images/dropzone-showcase.png" alt="LiveUX FileManagerBundle v0.3.0 — Modal-less Dropzone Component (Light & Dark Mode)" width="100%">
</p>

---

## ステップ 1: `user_scope` 付きプロファイルを設定する

`config/packages/liveux_file_manager.yaml` を編集します：

```yaml
liveux_file_manager:
    volumes:
        prints:
            label: '顧客印刷ファイル'
            driver: LocalFileSystem # または AwsS3 (MinIO / Cloudflare R2 / Backblaze B2)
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
                bypass_roles: ['ROLE_ADMIN'] # 管理者は分離をバイパスしてルート全体を表示
                allow_anonymous: false       # 未認証ユーザーは 403 (フェイルクローズ)
```

---

## ステップ 2: Twig に `<twig:LiveUX:FileManager:Dropzone />` を配置する

手動での JS/CSS インポートは不要です。Symfony UX `autoimport` により `dropzone_controller.js` (`6.4 KB` gzip) と `dropzone.css` (`1.7 KB` gzip) が自動遅延読み込みされます：

```twig
<form method="post" action="{{ path('order_save_artwork') }}">
    <twig:LiveUX:FileManager:Dropzone
        profile="customer_prints"
        name="box_logo"
        id="box_logo"
        :showLibrary="true"
        :multiple="false"
        libraryLabel="保存済みロゴ"
    />
    <button type="submit">保存</button>
</form>
```

---

## ステップ 3: JavaScript & LiveComponent イベント

アップロードや選択のたびに hidden `<input>` が更新され（`input` + `change` 発火）、`liveux-fm:dropzone-select` イベントが発火します：

```javascript
document.addEventListener('liveux-fm:dropzone-select', (event) => {
    const { value, values, item, items, name, source } = event.detail;
    console.log({ name, value, source, thumb: item?.thumbUrl });
});
```

---

## ステップ 4: 管理者ビュー (`ROLE_ADMIN`)

```twig
<twig:LiveUX:FileManager:Browser profile="customer_prints" height="700px" />
```

---

## Dropzone バリアント (`variant`) とカスタムデザイン

<p align="center">
  <img src="../images/dropzone-variants.png" alt="LiveUX FileManagerBundle — 5 Dropzone Variants (default, compact, minimal, card, avatar)" width="100%">
</p>

- **5 つの組み込みバリアント:** `variant="default" | "compact" | "minimal" | "card" | "avatar"`（例: `<twig:LiveUX:FileManager:Dropzone profile="customer_prints" variant="minimal" name="logo" />`）。
- **独自デザイン:** `class` で CSS 変数（`--liveux-fm-dz-bg`, `--liveux-fm-dz-primary`, `--liveux-fm-dz-border`, `--liveux-fm-dz-radius`）を上書きするか、`templates/bundles/FileManagerBundle/components/Dropzone.html.twig` でテンプレートを上書きし、`data-controller` と Stimulus ターゲット（`input`, `dropArea`, `fileInput`, `progressBox`, `selectedList`, `libraryGrid`）を保持してください。
- **送信時の遅延アップロードと安全なロールバック (`v0.3.5`):** `:autoUpload="false"` を指定すると、選択時は `0` バイト送信でローカルキューとプレビューを保持し、`<form>` 送信時の自動アップロードや `uploadPending()` / `rollbackSessionUploads()`（使い捨て HMAC トークン）、および `UploadRollbackService::deleteByProfilePath()` による PHP 物理削除が利用できます。
