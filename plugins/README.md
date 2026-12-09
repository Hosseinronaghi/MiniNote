# MiniNote plugins

Runtime plugins installed from **Settings → Plugins** are placed in this directory.
Do not expose plugin files directly over HTTP. The included `.htaccess` blocks direct web access on Apache-compatible hosts.

A plugin ZIP must contain a `plugin.json` file at its root. Install only plugins you trust: an enabled plugin can execute PHP code in the MiniNote process.
