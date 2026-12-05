# Vercel deployment

Run commands from `matanao-disaster-ai`, not the parent repository. Vercel uses
`Dockerfile.vercel` to build PHP 8.4, production Composer dependencies, and Vite
assets. The document root is `public/`.

## Required environment variables

Configure these in Vercel before deploying:

- `APP_KEY`: use the existing application key; never generate one per instance.
- `APP_URL`: the final HTTPS deployment URL.
- `DB_CONNECTION=pgsql` and the existing Supabase `DB_HOST`, `DB_PORT`,
  `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, and `DB_SSLMODE=require`.
- `SUPABASE_URL`, `SUPABASE_ANON_KEY`, `SUPABASE_MEDIA_EMAIL`, and
  `SUPABASE_MEDIA_PASSWORD` for private Supabase evidence storage.

Do not copy a Windows `SUPABASE_CA_BUNDLE` path to Vercel. The image uses system
certificate authorities. Keep `.env` files out of source uploads and Docker
images. Do not expose secrets through `VITE_*` variables.

Production defaults in the image disable debugging, log to stderr, use encrypted
cookie sessions, use an in-memory cache per request, and run queued work
synchronously. `EVIDENCE_STORAGE=supabase` stores photos in the private
`mobile-evidence` bucket. Local development can use the same setting; tests use
fake local storage unless testing the Supabase integration. The proxy headers are trusted
only when explicitly enabled or running on Vercel.

## Evidence storage and recommendations

Web and Laravel API uploads use the private Supabase bucket. The database stores
permanent `supabase://mobile-evidence/` references; display URLs are signed and
expire after one hour. Updates preserve retained objects, and removed photos are
deleted through Supabase Storage. No public bucket or service-role key is used.
The media-service deletion policy and officer access to attached photos are
configured by the two `2026_11_13` migrations. Officers can read web uploads
attached to their own reports and accidents.

To migrate legacy local photos, run `php artisan evidence:migrate-to-supabase`
on the machine holding the original files. Use `--dry-run` first and optionally
`--source=path/to/backup`. The command verifies remote downloads before updating
references and preserves all local files. Missing files are reported and skipped.

Production refinement uses Ollama Cloud directly from the Laravel backend.
Set these variables in this Vercel project's **Production** environment:

```env
OLLAMA_MODE=cloud
OLLAMA_ENABLED=true
OLLAMA_BASE_URL=https://ollama.com
OLLAMA_API_KEY=<your-server-side-Ollama-key>
OLLAMA_MODEL=<cloud-model-ID-available-to-your-account>
OLLAMA_CONNECT_TIMEOUT=5
OLLAMA_TIMEOUT=30
```

Create a key at https://ollama.com/settings/keys and store `OLLAMA_API_KEY` as a
sensitive Vercel variable. Do not put it in frontend code, a `VITE_*` variable,
or Git. Redeploy after setting or changing variables. Use a cloud API model ID
from your account's catalog or `GET https://ollama.com/api/tags`; local CLI names
with `:cloud` can differ from direct cloud API names. No model is assumed.

The backend sends a bearer-authenticated, non-streaming request to
`https://ollama.com/api/generate`. Cloud requests omit `format` because Ollama
Cloud does not currently support structured outputs; the prompt requests JSON
and the returned fields are validated. Redirects are disabled to keep the key
from being forwarded to another endpoint. HTTP errors, timeouts, missing keys,
missing models, invalid output, and credit/rate limits preserve the complete
decision-tree result and show an explicit unavailable status. Cloud mode never
falls back to your PC. No API key or provider error body is returned to clients.

Ollama's current pricing lists token-based cloud usage and paid plans; do not
assume a recurring free allowance. This integration does not create an account,
buy credits, or subscribe to a plan. Check your account's available balance and
model access before enabling cloud requests: https://ollama.com/pricing.

Local development remains available with `OLLAMA_MODE=local`,
`OLLAMA_BASE_URL=http://127.0.0.1:11434`, and an installed `OLLAMA_MODEL`.
Local mode does not send the cloud API key. See `docs/recommendation-algorithm.md`
for local setup. Supabase remains the database and evidence store.

Review the existing Supabase schema before running migrations. Deployment does
not run migrations or seeders automatically.

## Deploy and verify

1. Sign in with `vercel login` and link/create the intended Vercel project.
2. Set the required environment variables securely in that project.
3. Run `vercel deploy --prod`.
4. Check `/up`, `/login`, a login/logout cycle, and authenticated database pages.
5. Verify a photo upload, retained photos after editing, and image deletion.

The Docker image has not been built locally unless Docker is available.
