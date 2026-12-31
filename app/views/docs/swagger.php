<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <title>Zen PHP v11.0.0 — OpenAPI Documentation</title>
  <link rel="stylesheet" type="text/css" href="https://unpkg.com/swagger-ui-dist@5/swagger-ui.css">
  <link rel="icon" type="image/png" href="https://unpkg.com/swagger-ui-dist@5/favicon-32x32.png" sizes="32x32" />
  <style>
    html { box-sizing: border-box; overflow-y: scroll; }
    *, *:before, *:after { box-sizing: inherit; }
    body { margin: 0; background: #0f172a; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif; }
    .swagger-ui .topbar { display: none; }
    .swagger-ui { filter: invert(88%) hue-rotate(180deg); }
    .header-banner {
      background: linear-gradient(135deg, #1e293b, #0f172a);
      color: #ffffff;
      padding: 20px 32px;
      border-bottom: 1px solid #334155;
      display: flex;
      justify-content: space-between;
      align-items: center;
    }
    .header-banner h1 { margin: 0; font-size: 1.4rem; font-weight: 800; color: #38bdf8; }
    .header-banner p { margin: 4px 0 0 0; color: #94a3b8; font-size: 0.875rem; }
    .badges { display: flex; gap: 8px; align-items: center; }
    .badge { background: #0284c7; color: white; padding: 4px 10px; border-radius: 9999px; font-size: 0.75rem; font-weight: 600; text-decoration: none; }
    .badge.secondary { background: #334155; color: #e2e8f0; }
  </style>
</head>
<body>
  <div class="header-banner">
    <div>
      <h1>⚡ Zen PHP Framework — Live OpenAPI 3.0 Spec</h1>
      <p>Auto-generated directly from your registered Zen PHP routes &amp; modules.</p>
    </div>
    <div class="badges">
      <a href="/docs/scalar" class="badge" style="background:#7c3aed">Scalar UI</a>
      <a href="/docs/openapi.json" class="badge secondary" target="_blank">openapi.json</a>
      <a href="/docs/postman.json" class="badge secondary" target="_blank">postman.json</a>
      <span class="badge">v11.0.0 &bull; <?= e(strtoupper(\App\Core\App::frontendMode())) ?></span>
    </div>
  </div>

  <div id="swagger-ui"></div>

  <script src="https://unpkg.com/swagger-ui-dist@5/swagger-ui-bundle.js" charset="UTF-8"></script>
  <script src="https://unpkg.com/swagger-ui-dist@5/swagger-ui-standalone-preset.js" charset="UTF-8"></script>
  <script>
    window.onload = function() {
      window.ui = SwaggerUIBundle({
        url: '/docs/openapi.json',
        dom_id: '#swagger-ui',
        deepLinking: true,
        presets: [
          SwaggerUIBundle.presets.apis,
          SwaggerUIStandalonePreset
        ],
        layout: 'StandaloneLayout'
      });
    };
  </script>
</body>
</html>
