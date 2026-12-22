# Contributing to Safe Retire

## Workflow

1. Branch from `main`: `feature/<short-name>` or `fix/<short-name>`.
2. Commit in small steps (see message format below).
3. Run `composer run lint` and `composer run phpcs` before pushing.
4. Open a pull request. Describe what changed and how you tested it; add screenshots for UI changes.
5. A maintainer reviews and merges. Only maintainers tag releases.

## Commit messages

[Conventional Commits](https://www.conventionalcommits.org/): `type: short summary in the imperative`.

| Type | Use for |
| --- | --- |
| `feat` | New feature |
| `fix` | Bug fix |
| `docs` | Documentation only |
| `style` | CSS or formatting, no logic change |
| `refactor` | Code change with the same behaviour |
| `ci` | GitHub Actions |
| `chore` | Tooling, version bumps, releases |

Example: `fix: treat pb_loc=0 as all locations`

## Code rules

- WordPress Coding Standards (`phpcs.xml.dist`).
- Prefix everything global with `safe_retire_` (options, transients, hooks); code lives in the `Safe_Retire` class.
- Sanitize every input, escape every output, check a nonce and a capability on every action.
- No external scripts or styles from CDNs; bundle assets.
- Keep the plugin fail-closed: any doubt during inspection blocks the move to Trash.
- Add new behaviour behind a filter or action where an add-on may need to change it, and document it in `docs/developer-api.md`.

## Releasing (maintainers)

1. Update the version in the `safe-retire.php` header and `Stable tag` in `readme.txt`.
2. Move `[Unreleased]` entries in `CHANGELOG.md` under the new version; add the same notes to the readme `== Changelog ==`.
3. Commit `chore: release x.y.z`, then tag `x.y.z` and push the tag. The deploy workflow publishes it to WordPress.org.
