# Deployment Notes

The current Laravel application uses MySQL and private local evidence storage.
A hosted installation needs a reachable database and persistent storage for
`storage/app/private` and `storage/app/public`. Serve the application from
`public/` and configure `APP_KEY`, `APP_URL`, and the database connection on
the host. Keep environment files outside source uploads and container images.

`Dockerfile.vercel` is retained for the earlier hosting setup. It needs a
MySQL-capable PHP runtime and persistent evidence storage before it can deploy
the current application. The local setup is documented in
[Local MySQL and Laravel Herd](docs/mysql-herd-migration.md).

## Recommendation Refinement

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

For local Ollama configuration, see
[Recommendation Algorithm](docs/recommendation-algorithm.md).
