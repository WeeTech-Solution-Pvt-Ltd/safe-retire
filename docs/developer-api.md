# Developer API

## Inspect without changing anything

```php
$report = Safe_Retire::scan( $post_id );
```

Returns an array:

| Key | Type | Meaning |
| --- | --- | --- |
| `post_id` | int | The post or page inspected |
| `status` | string | `complete` or `incomplete` |
| `count` | int | Number of references found |
| `references` | array | Each item: `source_id`, `source_title`, `source_type`, `how` |
| `truncated` | bool | `true` when the 1,000-candidate limit was reached |
| `checked`, `not_checked` | string[] | Human-readable coverage lists |
| `error` | string\|null | Why the inspection is incomplete |
| `elapsed_ms` | int | Time taken |

`incomplete` never means "no references".

## Allow one Trash attempt

```php
$result = Safe_Retire::allow_once( $post_id, 'Replaced by the 2027 guide; links updated' );
if ( is_wp_error( $result ) ) {
	// No permission, or empty reason.
}
wp_trash_post( $post_id );
```

Requires the `delete_post` capability and a non-empty reason. It applies to the current request only, and the reason is written to the decision log. There is no override button in the admin.

## WP-CLI

```bash
wp safe-retire check 123
```

Prints the inspection report as JSON. It changes nothing.

## REST API

A blocked `DELETE /wp/v2/posts/<id>` or `/wp/v2/pages/<id>` (move to Trash) returns HTTP 409:

```json
{
  "code": "safe_retire_references_found",
  "message": "3 references found. This item was not changed.",
  "data": { "status": 409 },
  "safe_retire": { "blocked": true, "status": "complete", "references": 3, "checked": ["…"], "not_checked": ["…"] }
}
```

`code` is `safe_retire_inspection_incomplete` when the inspection could not finish.

## Stored data

| Data | Where | Removed |
| --- | --- | --- |
| Last 200 decisions | Option `safe_retire_log` | On uninstall (every site on multisite) |
| Admin notices | Transient `safe_retire_notice_<user id>`, 2 minutes | Expires |
