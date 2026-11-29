# Revisions Digest

**This is a work in progress.**

A WordPress plugin which generates digests of changes to content via their revisions. This allows users to keep track of changes to content which they may be interested in - for example changes to pages on a documentation website.

Digests can be consumed via:

* [x] A dashboard widget
* [x] Email
* [x] An RSS feed
* [x] A REST API endpoint

The default duration for a digest is weekly. This can be changed to daily or monthly under **Settings → Reading → Revisions Digest Period**, which controls the dashboard widget and RSS feed.

## Who can see what

The dashboard widget, RSS feed and REST endpoint are limited to users with the `edit_posts` capability, and each user only sees changes to posts they are allowed to edit. The capability can be changed with the `revisions_digest_view_capability` filter:

```php
add_filter( 'revisions_digest_view_capability', function () {
	return 'edit_others_posts';
} );
```

Whatever the channel, a digest never includes:

* Password protected posts.
* Autosaves, which hold edits that have not been saved to the post.
* Changes made before a post was published.
* Trashed posts that were not published when they were trashed.

`Digest::get_changes()` returns the digest for the whole site. Custom code that shows it to a user should pass the result through `Digest::filter_for_user()` first.

## New Helper Class API

The plugin now includes a `Digest` helper class that encapsulates all revisions digest functionality with enhanced features:

### Basic Usage

```php
use RevisionsDigest\Digest;

// Create a digest for the last week (default)
$digest = new Digest();
$changes = $digest->get_changes();

// Get changes with intelligent descriptions
$described_changes = $digest->get_grouped_changes();
```

### Time Periods

```php
// Get changes from different periods
$day_digest = new Digest(Digest::PERIOD_DAY);
$week_digest = new Digest(Digest::PERIOD_WEEK);
$month_digest = new Digest(Digest::PERIOD_MONTH);
```

### Grouping Options

```php
// Group changes by different criteria
$by_user = new Digest(Digest::PERIOD_WEEK, Digest::GROUP_BY_USER);
$by_date = new Digest(Digest::PERIOD_WEEK, Digest::GROUP_BY_DATE);
$by_post = new Digest(Digest::PERIOD_WEEK, Digest::GROUP_BY_POST);
$by_taxonomy = new Digest(Digest::PERIOD_WEEK, Digest::GROUP_BY_TAXONOMY);
```

### Convenience Functions

```php
// Backward compatible function (still works)
$changes = \RevisionsDigest\get_digest_changes();

// New functions for enhanced functionality
$period_changes = \RevisionsDigest\get_digest_changes_for_period(Digest::PERIOD_DAY);
$described_changes = \RevisionsDigest\get_digest_with_descriptions(Digest::PERIOD_WEEK, Digest::GROUP_BY_USER);
```

### Intelligent Descriptions

The class provides intelligent descriptions for changes:

- "Adam made small changes yesterday"
- "Sarah made major changes 3 days ago" 
- "Thomas and Ann both made 5 changes in the last week"
- "3 authors made 12 changes in the last month"

## Features

- **Full lifecycle**: edits, newly published content, and removed (trashed) content
- **Multiple time periods**: day, week, month, or custom timeframes
- **Flexible grouping**: by date, user, post, or taxonomy
- **Intelligent descriptions**: contextual descriptions of who changed what and when
- **Backward compatibility**: all existing functions continue to work unchanged
- **Clean API**: object-oriented interface with sensible defaults

## WP-CLI

When WP-CLI is available the plugin registers a `revisions-digest` command:

```bash
# List recent changes (defaults: --period=week --group-by=post --format=table)
wp revisions-digest list
wp revisions-digest list --period=month --group-by=user --format=json

# Clear all cached digests
wp revisions-digest flush-cache
```

## Webhooks

Add one or more http(s) URLs under **Settings → Reading → Revisions Digest Webhooks** (one per line). Once per digest period a JSON summary is POSTed to each URL:

```json
{
  "text": "Example Site — 3 content changes in the latest digest.",
  "changes": [
    { "post_id": 42, "title": "Getting Started", "link": "https://…", "authors": 2 }
  ]
}
```

The top-level `text` field works directly with Slack incoming webhooks. Customize the body with the `revisions_digest_webhook_payload` filter.

## Minimum Requirements

**PHP:** 7.1  
**WordPress:** 4.8  

## Development

### Requirements

Development tooling (PHPStan, PHPCS, PHPUnit) requires **PHP 7.4+**. The runtime requirement remains PHP 7.1 for production use.

### Installation

Install PHP dependencies:

```bash
composer install
```

Install JavaScript/CSS development dependencies:

```bash
npm install
```

### Linting

This project uses WordPress coding standards for both PHP and JavaScript/CSS.

**PHP Linting:**

```bash
# Check for issues
composer lint

# Auto-fix issues
composer lint:fix
```

**JavaScript/CSS Linting:**

```bash
# Check for issues
npm run lint

# Auto-fix issues
npm run lint:fix
```

### Static Analysis

This project uses [PHPStan](https://phpstan.org/) for static analysis at level 5.

```bash
# Run PHPStan
composer phpstan
```

### Pre-commit Hooks

This project uses [husky](https://typicode.github.io/husky/) and [lint-staged](https://github.com/lint-staged/lint-staged) to automatically run linters on staged files before each commit. After running `npm install`, the pre-commit hook will be installed automatically.

### Running Tests

First, set up the WordPress test suite:

```bash
bin/install-wp-tests.sh <db-name> <db-user> <db-pass> [db-host] [wp-version]
```

Then run tests:

```bash
./vendor/bin/phpunit
```
