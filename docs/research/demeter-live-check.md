# Demeter live check

Run on 2026-12-03 against Demeter's Blockfrost-compatible ports
(`https://cardano-{network}.blockfrost-m1.dmtr.host/api/v0`) with free-tier keys
for mainnet, preprod and preview. Key sent in the `project_id` header. No
Blockfrost key was available, so there is no side-by-side comparison with
blockfrost.io.

## Endpoints CardanoPress calls

All returned 200 with Blockfrost-shaped JSON on all three networks:

| Endpoint | Notes |
|---|---|
| `genesis` | `network_magic` 764824073 / 1 / 2 (mainnet / preprod / preview) |
| `blocks/latest` | |
| `epochs/latest` | |
| `epochs/{n}/parameters` | every field `cardanopress/src/Blockfrost.php:246-260` reads is present, including `min_utxo` (same value as `coins_per_utxo_size`) |
| `pools/{id}` | one mainnet call took 6.8 s (heavy route); others about 1-2 s |
| `pools/{id}/metadata` | |
| `accounts/{stake}` | |
| `accounts/{stake}/history?page&order` | |
| `accounts/{stake}/addresses/assets?page` | |
| `addresses/{addr}` | |
| `assets/{asset}` | |
| `epochs/{n}/stakes/{pool}?page` | |

## History retention

No pruning seen. `epochs/{n}/stakes/{pool}` returned data 200 epochs back on
every network (mainnet epoch 471, current 671), and `accounts/{stake}/history`
in ascending order started at the account's first active epoch (mainnet 317,
preprod 41, preview 388).

## Keys and networks

- All three keys start with `blockfrost` (30 characters). The key does not name
  its network.
- The key decides the network: the preview key sent to the mainnet host returned
  `network_magic` 2. `/genesis` is the only reliable way to learn a key's network.
- The `dmtr-api-key` header also works.

## Errors

- Invalid key: 401 with an empty body.
- Malformed address or stake address: 400,
  `{"status_code":400,"error":"Bad Request","message":"..."}`.
- Unknown address: 404, `{"status_code":404,"error":"Not Found","message":"The requested component has not been found."}`.
- Rate limit: 429 with no `Retry-After` header. A sequential burst of 40
  `accounts/{stake}/history?count=100` calls got 10-16 responses of 429 on the free
  tier. The client must back off on 429 by itself; paged loops (ISPO export,
  account history) will hit this.

## Plan limits (Demeter pricing page, 2026-12-03)

| Tier | Minimum | Per 100k requests | Requests/s | Daily limit |
|---|---|---|---|---|
| Free | $0 | $0 | 5 | ~430,000 |
| Flexible | $0 | $0.30 | 20 | ~1,700,000 |
| Pro I | $50 | $0.26 | 100 | ~8,600,000 |
| Pro II | $150 | $0.23 | 300 | ~26,000,000 |

For comparison, Blockfrost's free Starter plan allowed 50,000 requests a day, so
Demeter's free tier is larger per day but caps the rate at 5 per second.
