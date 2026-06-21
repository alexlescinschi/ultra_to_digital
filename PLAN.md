# Ultra eShop Sync — Plan de realizare plugin WordPress

## 1. Context

**API-ul Ultra eShop** (eshop.ultra.md) — platforma distribuitorului **ULTRA DISTRIBUTION** (Moldova).
Site-ul tău (`DIGITAL WAY STORE SRL`) e dealer B2B cu acces la catalogul lor.

### Date reale (verificate 18.06.2026)

| Resursă | Cantitate |
|---|---|
| Produse totale | 37.034 |
| Produse cu stoc > 0 | 11.568 |
| Categorii | 362 |
| Branduri | 1.235 |
| Curs valutar | 17.58 MDL/USD |
| Limită API | 1000 cereri/zi |
| Token valabilitate | ~30 zile |

### Ce se sincronizează (verificat din API-ul real)

| Ce | Din API | Cum apare în WooCommerce |
|---|---|---|
| Nume produs | `product_name` (JSON: ro, ru, en) | Titlu produs (română) |
| Descriere | `description` + `description_by_language` | Conținut produs |
| Stoc | `quantity` | Stock quantity + stock status |
| Imagini | `image_urls` (array webp pe CDN) | Featured image + galerie, Media Library |
| Specificații | `property_groups` (grupate, multilingve) | Atribute globale WooCommerce (filtre layered nav) |
| Preț recomandat (lei) | `fixed_price` (MDL direct, rate=1) | Regular price |
| Preț dealer | `user_price` (USD, rate 17.58) | Meta _ultra_user_price_mdl |
| Preț D | `price_d` (USD) | Meta _ultra_price_d |
| Preț promo | `promo_b2b` (MDL) | Meta _ultra_promo_b2b |
| Categorii ierarhice | `category.hierarchy` (array părinte→copil) | WooCommerce product_cat cu `parent` |
| Brand | `brand` (uuid + name) | Atribut global `pa_brand` |

### Endpoint-uri API folosite

| Metodă | Path | Utilitate |
|---|---|---|
| POST | `/api/login` | Autentificare (email + parolă → token) |
| GET | `/api/product?limit=&offset=` | Listă produse paginată |
| GET | `/api/product/:id` | Detaliu produs |
| POST | `/api/product/batch` | Produse multiple (batch de 100) |
| GET | `/api/category` | Listă categorii |
| GET | `/api/category/:uuid` | Detaliu categorie |
| GET | `/api/brand` | Listă branduri |
| GET | `/api/brand/:uuid` | Detaliu brand |
| GET | `/api/quantity` | Toate stocurile |
| POST | `/api/quantity/batch` | Stocuri multiple |
| GET | `/api/changes?since=...&limit=` | Modificări incrementale |

### Endpoint-uri care NU există (testat, returnează 404)

- `/health`
- `/auth/token`
- `/api/price/:id`

---

## 2. Structura pluginului

```
ultra-eshop-sync/
├── ultra-eshop-sync.php          # Bootstrap: hook-uri, activation, deactivation, uninstall
├── cron.php                      # CLI entrypoint pentru cPanel cron job
├── includes/
│   ├── helpers.php               # Funcții utilitare (extract RO, lock, mapare produse, settings)
│   ├── class-db.php              # Tabele sync_log + sync_state (create/drop/CRUD)
│   ├── class-logger.php          # Logging pe 4 nivele (debug/info/warning/error)
│   ├── class-ultra-api.php       # HTTP client (auth, rate limit 800/zi, retry×3, 401 re-auth)
│   ├── class-settings.php        # Pagină admin (credentiale, preț, imagini, atribute, butoane)
│   ├── class-category-sync.php   # Categorii ierarhice din hierarchy array
│   ├── class-brand-sync.php      # Branduri ca atribut global pa_brand
│   ├── class-attribute-sync.php  # property_groups → atribute WooCommerce globale
│   ├── class-image-sync.php      # Descărcare webp în Media Library, deduplicare
│   ├── class-price-sync.php      # fixed_price (MDL) regular, meta pentru celelalte prețuri
│   ├── class-stock-sync.php      # Stocuri batch, status auto draft/publish
│   ├── class-product-sync.php    # Orchestrează import per produs (streaming, fără cache)
│   ├── class-delta-sync.php      # Sync incremental /api/changes?since=...
│   └── class-sync-manager.php    # Orchestrator: full sync (manual) + delta sync (cron)
└── languages/
    └── ultra-eshop-sync-ro_RO.po
```

**16 fișiere, ~2200 linii de cod.**

---

## 3. Arhitectura

```
┌─────────────────────────────────────────┐
│           cPanel Cron Job               │
│  php -f /cale/plugin/cron.php           │
│  (la fiecare oră)                       │
└─────────────────┬───────────────────────┘
                  │
                  ▼
┌─────────────────────────────────────────┐
│          WordPress Plugin               │
│                                         │
│  ┌──────────┐  ┌──────────────────┐     │
│  │ Settings │  │ Sync Manager     │     │
│  │ Page     │  │ (orchestrator)   │     │
│  │ (admin)  │  │                  │     │
│  │          │  │ full_sync() ← buton manual   │
│  │ Butoane: │  │ delta_sync() ← cron orar     │
│  │ - Sync   │  │                  │     │
│  │ - Test   │  └────────┬─────────┘     │
│  │ - Reset  │           │               │
│  └──────────┘     ┌─────┼─────┐         │
│                   ▼     ▼     ▼         │
│             CatSync ProdSync DeltaSync  │
│             BrdSync StockSync           │
│             AttrSync ImgSync PriceSync  │
│                   │                     │
│                   ▼                     │
│            ┌─────────────┐              │
│            │ UESync_API  │              │
│            │ (HTTP, auth, │              │
│            │  rate limit) │              │
│            └──────┬──────┘              │
│                   │                     │
│  ┌──────────┐     │                     │
│  │ DB Layer │     │                     │
│  │ Logging  │     │                     │
│  └──────────┘     │                     │
└───────────────────┼─────────────────────┘
                    ▼
          https://eshop.ultra.md
```

---

## 4. Flow-ul de sincronizare

### 4.1 Sincronizare completă (doar manual, buton)

```
1. Verifică lock file (PID alive check)
2. set_time_limit(0) + wp_raise_memory_limit()
3. Autentificare API: POST /api/login
4. CategorySync: GET /api/category (362) → upsert product_cat
5. BrandSync: GET /api/brand (1235) → upsert pa_brand terms
6. ProductSync: iterează paginat GET /api/product?limit=100&offset=...
   Pentru fiecare produs (streaming, fără cache):
     a. Caută după SKU=ultra_code, apoi meta _ultra_code
     b. Dacă nu există: wp_insert_post (draft) + wp_set_object_terms('simple')
     c. Setează nume (RO), descriere, SKU
     d. PriceSync: fixed_price ca regular price (MDL)
     e. CategorySync.ensure: creează ierarhia din hierarchy[]
     f. BrandSync.set: atașează termen pa_brand
     g. Stock: quantity → stock_quantity + stock_status
     h. Status: publish (stoc>0) / draft (stoc=0, setare)
     i. AttributeSync: property_groups → atribute globale (pa_...)
     j. ImageSync: descarcă webp, Media Library, featured+galerie
     k. Salvează produsul → next
   Dacă remaining_requests < 120 → pause (continuare la următorul sync)
7. Salvează last_full_sync timestamp
8. cleanup_old_logs (păstrează ultimele 100)
9. Release lock
```

### 4.2 Sincronizare incrementală (cron, la fiecare oră)

```
1. Verifică dacă există un sync anterior (last_full_sync SAU last_delta_since)
   Dacă NU → skip (trebuie sync complet prima dată)
2. GET /api/changes?since={last_delta_since}&limit=500
3. Iterează changes (max 10 iterații dacă has_more=true):
   - entity=product → colectează ultra_codes
   - entity=quantity → colectează ultra_codes (fără duplicate cu product)
   - entity=category → handle_category_change (create/update/delete)
   - entity=brand → handle_brand_change (create/update/delete)
4. Pentru product_codes colectate: POST /api/product/batch → sync_single_product
5. Pentru quantity_codes rămase: sync_stock_batch_from_changes
6. Salvează last_delta_since = next_since
7. Release lock
```

### 4.3 Streaming (fără cache)

```
Paginare API: GET /product?limit=100&offset=0
  ├── Produs 1: extrage → salvează ACUM → next
  ├── Produs 2: extrage → salvează ACUM → next
  ├── ...
  └── Produs 100: extrage → salvează ACUM
  ↓
Paginare API: GET /product?limit=100&offset=100
  └── (continuă)
```

Dacă pică la produsul #437:
- #1–#436 sunt deja în site ✅
- #437+ rămân din sync-ul anterior (sau goale)
- La reluare, sync-ul incremental preia modificările
- Un sync complet nou poate fi reluat de la offset-ul salvat

---

## 5. Cron cPanel

```
0 * * * * /usr/local/bin/php /home/user/public_html/wp-content/plugins/ultra-eshop-sync/cron.php > /dev/null 2>&1
```

- Nu depinde de vizitatori
- Rulează direct CLI, fără web server
- Lock file previne execuții paralele
- Consum: ~1-5 cereri API per execuție

---

## 6. Configurare (Settings Page)

### Credentiale
- Email dealer
- Parolă API
- URL API (default: https://eshop.ultra.md)

### Sincronizare
| Setare | Opțiuni | Default |
|---|---|---|
| Limba implicită | Română / Rusă / Engleză | Română |
| Preț publicat | fixed_price (lei) / user_price (conv. USD) / ambele (regular+sale) | fixed_price |
| Import imagini | Doar stoc>0 / Toate / Fără | Doar stoc>0 |
| Imagine principală | Prima din listă / Fără | Prima |
| Nr. max. imagini | 1–30 | 10 |
| Atribute | Globale (filtre) / Meta / Fără | Globale |
| Brand ca atribut | Da / Nu | Da |
| Status fără stoc | Published / Draft / Pending | Draft |

### Limite
- Limită cereri/zi: 100–1000 (default 800)
- Log level: Debug / Info / Warning / Error

### Butoane
- **Rulează sync complet acum** — disabled dacă lock activ (cu PID check)
- **Testează conexiunea** — verifică auth + endpoint
- **Resetează stare** — șterge token, timestamp-uri, lock (cu confirmare JS)

---

## 7. Tabele DB

### `{$prefix}ultra_sync_log`

| Coloană | Tip | Descriere |
|---|---|---|
| id | BIGINT AUTO_INCREMENT | PK |
| sync_type | VARCHAR(20) | full / delta / stock / price |
| status | VARCHAR(20) | running / success / failed / paused / skipped |
| items_processed | INT | Total procesate |
| items_created | INT | Produse noi |
| items_updated | INT | Produse actualizate |
| items_skipped | INT | Sărite |
| errors | TEXT | Erori (JSON) |
| started_at | DATETIME | Început |
| finished_at | DATETIME | Sfârșit |
| duration_ms | INT | Durata în milisecunde |

### `{$prefix}ultra_sync_state`

| Coloană | Tip |
|---|---|
| option_name | VARCHAR(100) PK |
| option_value | LONGTEXT |

### Meta per produs (post_meta)

| Cheie | Conținut |
|---|---|
| _ultra_uuid | UUID-ul produsului din Ultra |
| _ultra_code | Codul produsului (SKU = același) |
| _ultra_synced_at | Timpul ultimei sincronizări |
| _ultra_user_price | Preț dealer (USD) |
| _ultra_user_price_mdl | Preț dealer convertit (MDL) |
| _ultra_fixed_price_mdl | Preț fix/recomandat (MDL) |
| _ultra_price_d | Preț D (USD) |
| _ultra_price_d_mdl | Preț D convertit (MDL) |
| _ultra_promo_b2b | Preț promoțional (MDL) |
| _ultra_user_price_rate | Cursul valutar la momentul sync-ului |
| _ultra_image_hash | Hash MD5 al URL-urilor imaginilor (deduplicare) |
| _ultra_property_groups | JSON brut cu toate specificațiile (dacă attributes_mode=meta) |

### Meta per atașament

| Cheie | Conținut |
|---|---|
| _ultra_image_url | URL-ul original al imaginii (deduplicare) |

---

## 8. Mapare produse (anti-duplicate)

1. **Primar**: `get_post_meta` cu `_ultra_code = $ultra_code`
2. **Fallback**: `wc_get_product_id_by_sku($ultra_code)` — dacă găsit, adaugă și meta `_ultra_code`
3. La import nou: SKU = ultra_code (setat în produs)
4. Produsul e identificat unic — nu se creează duplicate

---

## 9. Mecanisme de siguranță

| Mecanism | Ce previne |
|---|---|
| Lock file cu PID check | 2 sync-uri simultane, zombie lock după crash |
| Rate limit tracker (800/zi) | Depășirea limitei API de 1000 |
| Token auto-reîmprospătare | 401 → re-auth automat |
| Streaming produs-cu-produs | Pierdere date la crash (ce s-a salvat rămâne) |
| Imagini doar stoc>0 | Spațiu disk excesiv |
| Hash imagini (MD5) | Re-descărcare imagini neschimbate |
| Sanitizare setări | Input invalid în DB |
| set_time_limit(0) | Timeout PHP la sync lung |
| wp_raise_memory_limit | Depășire memorie la procesare |
| STDERR definit înainte de utilizare | Eroare pe host-uri fără STDERR definit |

---

## 10. Estimare performanță

| Operație | Cereri API | Timp |
|---|---|---|
| Sync complet (37k produse) | ~370 | 25–40 min |
| Sync delta (orar, modificări tipice) | 1–5 | sub 30 sec |
| Import 1 produs cu 9 imagini | 1 | 3–8 sec |
| Stock batch (100 produse) | 1 | 1–3 sec |

---

## 11. Ce NU face pluginul (v1.0)

- Nu trimite comenzi înapoi spre Ultra (doar inbound/import)
- Nu șterge produse care dispar din API (doar le marchează draft — setare)
- Nu traduce automat (folosește limba selectată din câmpurile multilingve)
- Nu face sync complet automat (doar manual, prin buton)
- Nu suportă produse variabile (doar simple)

---

## 12. Instalare (pași)

1. Copiază folderul `ultra-eshop-sync` în `wp-content/plugins/`
2. Activează pluginul din WP Admin → Plugins
3. Mergi la Setări → Ultra eShop Sync
4. Completează email-ul și parola API
5. Salvează setările
6. Apeși "Testează conexiunea" — verifică că funcționează
7. Apeși "Rulează sync complet acum" — aștepți 25-40 min
8. Copiază comanda cron afișată în setări în cPanel
9. Gata — sync-ul incremental rulează automat la fiecare oră

---

## 13. Depanare

| Problemă | Cauză probabilă | Soluție |
|---|---|---|
| Sync blocat | Lock file zombie | Apeși "Resetează stare" |
| Butonul sync arată "în desfășurare" dar nu rulează nimic | Lock file cu PID mort | Se verifică automat PID-ul acum (reparat) |
| Eroare 401 la test | Credențiale greșite | Verifică email/parolă |
| Eroare 429 (prea multe cereri) | Limită zilnică atinsă | Aștepți ziua următoare sau mărești limita |
| Imagini lipsesc | Produsul are stoc 0 | Setează import_images=all sau crește stocul |
| Categoriile nu-s ierarhice | Produsul nu are hierarchy[] | Se creează plat (fără părinte) |
| Cronul nu rulează | Cale greșită în cPanel | Verifică `which php` și calea absolută |
| Eroare "wp-load.php negăsit" | Structură atipică directoare | Adaugă calea corectă în $wp_load_paths |
