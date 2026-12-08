# Private file entry field — Claude manual test

This example shows a `PrivateFile` top-level field on entries. Sub-entry / repeater `PrivateFile` fields are ignored on the public site in v1.

## Collection

Create a collection `member_assets` with:

- `allow_public_read`: true
- Fields: `title` (text), `attachment` (type **Private file** / `privatefile`)

## Seed entries

1. **Public brochure** — `status: published`, visibility `public` (if User plugin), attach a private file everyone may download.
2. **Owner-only memo** — `status: published`, visibility `private` or relationship; attach a private file only the owner (or allowed relationships) may download.

## Detail template (`project/member_asset.html`)

```html
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>{title}</title>
  <script src="/birkly-client.js"></script>
</head>
<body>
  <h1>{title}</h1>
  <a class="birkly-private-file"
     data-collection="member_assets"
     data-slug="{slug}"
     data-field="attachment"
     hidden>Download</a>
</body>
</html>
```

List page: link to `member_asset.html?collection=member_assets&slug={slug}`.

## Steps from a fresh install

1. Upgrade to this branch; activate **User** plugin if testing visibility rules.
2. **Media → Private files**: upload `public.txt` and `secret.txt`.
3. **Collections**: create `member_assets` with a `PrivateFile` field `attachment`.
4. Create **Public brochure** with `public.txt`; create **Owner memo** with `secret.txt` and private visibility.
5. Deploy template above; open public brochure as **guest** — link appears after client load; download works.
6. Open owner memo as **guest** — link stays hidden.
7. Sign in as **owner** — owner memo link appears; download works.
8. Sign in as **another user** — owner memo link hidden; copied grant URL from owner returns 404.
9. Sign out — previously copied grant URL returns 404.
10. Editor **without** Private files permission: edit public entry, change title only, save — attachment unchanged.

## Cross-origin note

If the CMS and public site use different hosts, the site session cookie may not reach the API; private file links stay hidden. Do not loosen CORS or cookie settings — document hosting on the same site cookie domain instead.

## Masking elsewhere

- **AI / MCP reads**: `PrivateFile` values are empty (no file ID).
- **Webhooks / automations**: may include the bare file ID only (useless without a grant).
- **Sitemap / RSS / search**: no file URLs or grants.