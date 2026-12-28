# Authenticating requests

To authenticate requests, include an **`Authorization`** header with the value **`"Bearer {YOUR_AUTH_KEY}"`**.

All authenticated endpoints are marked with a `requires authentication` badge in the documentation below.

Los tokens administrativos con permiso <code>content:write</code> se emiten desde el panel <b>/admin/api-tokens</b> o mediante <code>php artisan api:token:create</code>.
