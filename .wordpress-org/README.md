# WordPress.org plugin directory assets

Upload these files to the plugin’s SVN `assets/` folder (not inside the plugin ZIP):

| File | Size |
|------|------|
| `icon-128x128.png` | 128×128 |
| `icon-256x256.png` | 256×256 |
| `banner-772x250.png` | 772×250 |
| `banner-1544x500.png` | 1544×500 |
| `screenshot-1.png` | Overview: filters, trend, culprits |
| `screenshot-2.png` | Request detail |
| `screenshot-3.png` | Slow SQL queries |
| `screenshot-4.png` | Period comparison |
| `screenshot-5.png` | Settings |

This folder is for repo convenience (e.g. `wp-cli` / deploy scripts). Do not ship it inside the distributable plugin package if your build excludes hidden dirs — wordpress.org reads assets from SVN separately.
