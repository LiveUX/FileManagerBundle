# LiveUX FileManagerBundle — Interactive Playground

Zero-backend, 100% client-side interactive preview of **LiveUX FileManager** using `IndexedDbTransport` (persisted in your browser).

> **Note:** This folder is excluded from Packagist distributions via `.gitattributes` (`export-ignore`). It is deployed to GitHub Pages via [`.github/workflows/pages.yml`](../.github/workflows/pages.yml).

## What You Can Test

- **9 built-in themes** + light/dark/auto mode (`tailwind`, `shadcn`, `bootstrap5`, `flowbite`, `daisyui`, `tabler`, `preline`, `material`, `unstyled`).
- **12 languages + Arabic RTL** live switcher.
- **6 SVG icon sets** (`classic`, `windows11`, `macos`, `linux`, `minimal`, `vscode`).
- **Client-side file operations** persisted in IndexedDB: drag & drop upload, folders, rename, move/copy, inline image editor, code/text preview, Recycle Bin, ZIP download, storage quota analytics.
- **Modal, OffCanvas & 5 picker variants** (`compact`, `card`, `dropzone`, `avatar`, `input`).

## Local Preview

```bash
npx serve playground
# or:
php -S 127.0.0.1:8088 -t playground
```

Open `http://127.0.0.1:8088/index.html` (or `vanilla-html.html` for a minimal embed example).

## GitHub Pages

Enable **Settings → Pages → Source: GitHub Actions** on the repository. After pushing to `main`, GitHub Pages serves this folder at:

https://liveux.github.io/FileManagerBundle/
