# Third-party notices

This file lists third-party source code that has been copied or adapted into
`apps/dashboard`. Packages installed from npm keep their own licence files in
`node_modules` and are not listed here.

## Studio Admin (next-shadcn-admin-dashboard)

- Source: https://github.com/arhamkhnz/next-shadcn-admin-dashboard
- Licence: MIT
- Used for: the structure of the app shell (collapsible sidebar, sticky topbar,
  command palette, theme switching and the pre-hydration theme boot script, client
  cookie helpers, navigation item model). Adopted selectively per
  `docs/adr/0014-dashboard-shell-from-studio-admin.md`; restyled with APIShield
  design tokens. No theme presets, demo pages or sample data were taken.
- Adapted files carry the header comment
  `Adapted from Studio Admin (MIT) — see THIRD_PARTY_NOTICES.md`.

```
MIT License

Copyright (c) 2024 Mohammed Arham Khan

Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all
copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
SOFTWARE.
```

## shadcn/ui

- Source: https://github.com/shadcn-ui/ui (components generated into
  `src/components/ui` with the `shadcn` CLI 4.24.1)
- Licence: MIT, Copyright (c) 2023 shadcn
