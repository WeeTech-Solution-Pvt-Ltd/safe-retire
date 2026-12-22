# Safe Retire

Checks known references before WordPress posts and pages are moved to Trash, so you do not break internal links by accident. Permanent deletion is not protected.

[WordPress.org](https://wordpress.org/plugins/safe-retire/) · [Developer API](docs/developer-api.md) · [Changelog](CHANGELOG.md)

Made by [WeeTech Solution](https://www.weetechsolution.com/). Free and open source (GPL-2.0-or-later).

![Safe Retire banner](.wordpress-org/banner-1544x500.png)

## What it does

- Scans for references the moment a post or page is moved to Trash: links in stored content (absolute, root-relative and `?p=` / `?page_id=` URLs), block navigation links, classic menu items and custom menu URLs.
- Blocks the move if references are found or the inspection cannot complete (fails closed).
- Bulk Trash continues past blocked items and reports moved, blocked, locked and failed items in one notice, with links to the content that references each blocked item.
- REST API Trash requests that are blocked return HTTP 409 with a Safe Retire error code.
- Keeps a local log of the last 200 decisions. Sends no data anywhere.

## What it does not do

- Permanent deletion, Empty Trash, automatic trash cleanup and forced deletion are **not** protected.
- Custom fields, page-builder data (Elementor, JetEngine), widgets, Customizer settings, theme or plugin code and external backlinks are **not** checked.
- "No references found" means none were found in the covered data, not "safe to delete".

Full coverage notes are in [readme.txt](readme.txt).

## Requirements

- WordPress 6.3 or later
- PHP 7.4 or later
- WordPress Trash enabled (`EMPTY_TRASH_DAYS` greater than zero)

## Installation

Install from WordPress.org (Plugins › Add New › search "Safe Retire") and activate. There are no settings. Test on a staging copy before using it on a large production site.

## Development

```bash
git clone https://github.com/WeeTech-Solution-Pvt-Ltd/safe-retire.git
cd safe-retire
composer install        # WordPress coding standards (dev only)
composer run lint       # PHP syntax check
composer run phpcs      # coding standards
```

- Branch from `main`, open a pull request, and follow [CONTRIBUTING.md](CONTRIBUTING.md).
- Releases: bump the version, add a changelog entry and push a tag such as `1.0.1`. GitHub Actions deploys the tag to WordPress.org.
- `.wordpress-org/` holds the banner, icon and screenshots for the WordPress.org listing.

## Support

- Free support: [WordPress.org support forum](https://wordpress.org/support/plugin/safe-retire/)
- Bugs and feature requests: [GitHub issues](../../issues)
- Security issues: see [SECURITY.md](SECURITY.md) (please do not open a public issue)

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
