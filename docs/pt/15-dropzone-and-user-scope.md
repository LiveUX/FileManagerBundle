# 15 — Componente Dropzone sem modal e isolamento por usuário (`user_scope`)

> **Adicionado em:** `v0.3.0` (`<twig:LiveUX:FileManager:Dropzone />` e `user_scope`)

Este guia passo a passo para iniciantes apresenta dois recursos principais introduzidos na **`v0.3.0`**:
1. Isolar automaticamente cada usuário autenticado do Symfony em sua própria subpasta privada (**`user_scope`**), enquanto administradores (`ROLE_ADMIN`) visualizam todas as pastas a partir da raiz.
2. Incorporar o componente leve **`<twig:LiveUX:FileManager:Dropzone />`** diretamente em formulários e Symfony UX LiveComponents sem abrir modais — com aba **"Meus arquivos"** para seleção em 1 clique.

<p align="center">
  <img src="../images/dropzone-showcase.png" alt="LiveUX FileManagerBundle v0.3.0 — Modal-less Dropzone Component (Light & Dark Mode)" width="100%">
</p>

---

## Passo 1: Configurar um perfil com `user_scope`

Abra `config/packages/liveux_file_manager.yaml`:

```yaml
liveux_file_manager:
    volumes:
        prints:
            label: 'Artes de impressão de clientes'
            driver: LocalFileSystem # ou AwsS3 (MinIO / Cloudflare R2 / Backblaze B2)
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
                bypass_roles: ['ROLE_ADMIN'] # Admins ignoram o isolamento e veem a raiz completa
                allow_anonymous: false       # 403 para usuários não autenticados
```

---

## Passo 2: Usar `<twig:LiveUX:FileManager:Dropzone />` no Twig

Sem imports manuais de JS/CSS — o Symfony UX `autoimport` carrega `dropzone_controller.js` (`6.4 KB` gzip) e `dropzone.css` (`1.7 KB` gzip) sob demanda:

```twig
<form method="post" action="{{ path('order_save_artwork') }}">
    <twig:LiveUX:FileManager:Dropzone
        profile="customer_prints"
        name="box_logo"
        id="box_logo"
        :showLibrary="true"
        :multiple="false"
        libraryLabel="Meus logotipos salvos"
    />
    <button type="submit">Salvar</button>
</form>
```

---

## Passo 3: Eventos JavaScript e LiveComponent

Cada upload ou seleção atualiza o `<input type="hidden">` (`input` + `change`) e dispara o evento `liveux-fm:dropzone-select`:

```javascript
document.addEventListener('liveux-fm:dropzone-select', (event) => {
    const { value, values, item, items, name, source } = event.detail;
    console.log({ name, value, source, thumb: item?.thumbUrl });
});
```

---

## Passo 4: Visão do administrador (`ROLE_ADMIN`)

```twig
<twig:LiveUX:FileManager:Browser profile="customer_prints" height="700px" />
```

---

## Variantes do Dropzone (`variant`) e design personalizado

<p align="center">
  <img src="../images/dropzone-variants.png" alt="LiveUX FileManagerBundle — 5 Dropzone Variants (default, compact, minimal, card, avatar)" width="100%">
</p>

- **5 variantes prontas:** `variant="default" | "compact" | "minimal" | "card" | "avatar"` (ex.: `<twig:LiveUX:FileManager:Dropzone profile="customer_prints" variant="minimal" name="logo" />`).
- **Design próprio:** Personalize as variáveis CSS (`--liveux-fm-dz-bg`, `--liveux-fm-dz-primary`, `--liveux-fm-dz-border`, `--liveux-fm-dz-radius`) via `class`, ou sobrescreva `templates/bundles/FileManagerBundle/components/Dropzone.html.twig` mantendo `data-controller` e os targets Stimulus (`input`, `dropArea`, `fileInput`, `progressBox`, `selectedList`, `libraryGrid`).
- **Envio diferido na submissão e rollback seguro (`v0.3.5`):** Use `:autoUpload="false"` para manter arquivos na fila local (`0` bytes na seleção) com pré-visualização local, interceptação automática de `<form>` ou chamadas `uploadPending()` / `rollbackSessionUploads()` (tokens HMAC de uso único), além de exclusão física em PHP via `UploadRollbackService::deleteByProfilePath()`.
