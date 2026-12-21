# Optional themes add-on

This add-on provides the 12 Gym Sessions-inspired color palettes for Squiddy Viewer. It is not
included in the standard `dist/` package.

1. Build it with `php build.php --themes-addon`.
2. Upload the contents of `dist/themes-addon/htdocs/` into the viewer's public web root, preserving
   the `addons/themes/` folders.
3. Set `ENABLE_THEME_ADDON` to `true` in the private `config.php`.

To remove the feature, set `ENABLE_THEME_ADDON` to `false` and delete the public `addons/themes/`
folder. If the setting is enabled but either asset is missing or unreadable, the viewer quietly
falls back to its built-in Classic appearance.