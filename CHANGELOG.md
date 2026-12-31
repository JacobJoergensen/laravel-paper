# Changelog

## Unreleased
* Changed `paginate` and `simplePaginate` to take their arguments in the same order as Laravel. The page is now the fourth argument
* Changed query methods to use Laravel's parameter names, like `callback` on `whereHas` and `id` on `find`
* Fixed `when` and `unless` treating a closure condition as always true
* Fixed route model binding ignoring a model's own `resolveRouteBindingQuery`
* Fixed `loadMorph` and `loadMorphCount` on a `PaperCollection` throwing
* Fixed `paginate` and `simplePaginate` ignoring the model's `$perPage`
* Fixed `loadSum` and `loadMax` on a model or `PaperCollection` throwing
* Fixed a deprecation notice on PHP 8.6 when a closure is used as a global scope
* Fixed a custom driver writing the slug into the file
* Fixed a model's `$collectionClass` being ignored
* Fixed `first`, `firstOrFail`, `sole`, `findMany` and `find` on a query ignoring a column list
* Fixed `find` on a query throwing for a null slug
* Fixed `whereNull` ignoring its `not` argument
* Fixed `PAPER_WATCH` turning the watcher off when set to `1`, `on` or `yes`

## Version 2.0.0-alpha.3 (2026-12-29)
* Added `findOrFail` on queries
* Added `withSum` and `withMax` to total a related column or find its highest value without loading the relation
* Added a closure and a column array to `ofMany` to limit which records it picks from
* Added `paper.model_paths` to let the `paper:*` commands and `optimize` find models outside `app/Models`
* Added support for the `strict` concurrency policy on a `#[Disk]` whose filesystem implements `ConditionalWriteContract`
* Improved `where`, `whereIn`, `whereBetween` and their variants to accept enums and dates
* Optimized `whereIn`, `whereNotIn`, `whereAttachedTo` and eager loading of `hasManyPaperByList` relations with many string values
* Optimized `exists` on a filtered query to stop at the first match
* Optimized `update`, `delete`, `increment`, `decrement` and `destroy` on many records to write the manifest once
* Fixed `whereIn`, `whereLike` and `whereBetween` called on the model not accepting `$not`
* Fixed queries on a column cast to a backed enum. Filters, `orderBy`, `ofMany` and aggregates now go by the stored value
* Fixed `where`, `whereIn` and `whereBetween` returning the wrong records on a column cast to a date
* Fixed `whereLike`, `whereRegexp` and their negated variants skipping numbers
* Fixed `where` with `like` or `not like` matching nothing when the pattern is a number
* Fixed `orderBy`, `min`, `max` and `ofMany` sorting uppercase before lowercase and `chapter-10` before `chapter-2`
* Fixed `orderBy` treating a missing value as equal to 0. It now sorts below every other value
* Fixed `all`, `find` and `get` ignoring a column list. They now throw `UnsupportedDatabaseQueryException`
* Fixed constraints on `latestOfMany`, `oldestOfMany` and `ofMany` choosing another record instead of testing the picked one
* Fixed `latestOfMany`, `oldestOfMany` and `ofMany` picking the wrong record when a global scope on the related model uses `inRandomOrder`
* Fixed `whereHas` and `withCount` applying a global scope's `limit` across every parent
* Fixed relations on a loaded model reading another content path after `getContentPath` changed
* Fixed `create` throwing when a `creating` listener sets the slug
* Fixed concurrent `save` and `delete` calls leaving an outdated record in the manifest
* Fixed `delete` dropping the body of a record whose body was not read yet
* Fixed `saveOrFail`, `updateOrFail`, `deleteOrFail` and `refreshForUpdate` going through a database connection. They now throw `UnsupportedDatabaseQueryException`
* Fixed queued jobs failing when they hold a Paper model or collection
* Fixed a class implementing `PaperModel` without the `Paper` trait passing as a Paper model
* Fixed `paper:validate --relations` checking references against cached records instead of the files on disk
* Fixed a record showing up twice on Windows and macOS after its file was renamed to another case outside the app
* Fixed an unquoted YAML date in UTC, like `2024-01-15T10:30:00Z`, losing its timezone
* Removed `counter` from `PaperRelation`. A custom relation implements `valueResolver` instead

## Version 2.0.0-alpha.2 (2026-12-08)
* Added `hasOnePaper` for one-to-one relations, picking the lowest slug or a column with `latestOfMany`, `oldestOfMany` and `ofMany`
* Added `--relations` to `paper:validate` to report references to missing records
* Added `withWhereHas` to filter by a relation and eager load the matching records in one call
* Added `withExists` and `loadExists` to mark whether a relation has any records
* Added `reorder` and `reorderDesc` to clear earlier orderings
* Added `whereBelongsTo` and `whereAttachedTo` with `or` variants to filter by a related model or collection
* Added `whereNot`, `orWhereNot`, `whereNone` and `orWhereNone` to exclude records matching a condition
* Improved `has`, `whereHas`, `whereRelation` and their `doesntHave` and `or` variants to accept nested relations like `author.posts`
* Improved `whereIn`, `whereLike` and `whereBetween` to accept a `$not` argument like Laravel
* Optimized `whereNull` and `whereNotNull` on columns with a built-in cast such as `datetime`, which no longer build every model
* Optimized `pluck`, `sum`, `min`, `max` and `avg` to read plain columns without building models
* Optimized `exists` to stop at the first match instead of sorting every record
* Optimized `save`, `delete` and body reads to resolve the content path fewer times
* Optimized eager loading of `hasManyPaper` relations
* Fixed `pluck` returning a string instead of a date for `created_at`
* Fixed `withoutGlobalScope` not removing a global scope's `inRandomOrder`
* Fixed `whereHas` and `withCount` applying a constraint's `limit` across every parent instead of rejecting it
* Fixed `orWhere` with a closure that adds no conditions matching every record
* Fixed `whereNotIn` with an empty list excluding records that lack the column
* Fixed `save` and `delete` failing on a model that uses the `Paper` trait and declares a `writer` method
* Fixed `InvalidModelException` not being thrown for a model with the `Paper` trait but no `PaperModel` interface
* Fixed a loaded model reading and writing another content path after `getContentPath` changed
* Fixed `save` throwing `StaleRecordException` on an unserialized model
* Fixed `save` overwriting the file before rejecting the driver's output
* Removed `bodySyntax` from `DriverContract`

## Version 2.0.0-alpha.1 (2026-11-27)
* Added `increment`, `decrement`, `incrementEach` and `decrementEach` on models and queries, with `*Quietly` variants on models
* Added `config/paper.php` to let the manifest use a dedicated cache store that survives `cache:clear`
* Added `paper.watch` to skip the directory scan on each request; on in `local` and off elsewhere by default
* Added `has`, `whereHas`, `whereRelation` and their `doesntHave` and `or` variants, with counts like `has('posts', '>=', 3)`
* Added a `PaperModel` interface and base class
* Added `PaperRelation` with `BelongsToPaper` and `HasManyPaper`; `query()` filters the records a relation covers
* Added `belongsToManyPaper` and `hasManyPaperByList` for many-to-many relations stored as a list of slugs
* Added eager loading with `with`, `load` and `loadMissing`, including nested relations like `author.posts`
* Added `withCount` and `loadCount` to count relations without loading them
* Added lazy loading on property access like `$post->author`
* Added `PaperCollection` as the default collection with `load`, `loadMissing` and `fresh`; a `#[CollectedBy]` class must extend it
* Added a chunk size to `lazy` for grouping eager loads
* Added `paperRelations` to list the relations a model declares
* Added `PaperQueryBuilder::driverFor` to read a model's driver
* Added `nested` to `#[ContentPath]` to read subdirectories, so `docs/guides/installation.md` gets the slug `guides/installation`
* Added `#[Disk]` to read a model from any Laravel filesystem disk
* Added optimistic concurrency, so `save` and `delete` throw `StaleRecordException` when the file changed after it was loaded. Set the policy with `paper.concurrency`
* Added `ConditionalWriteContract` for storage that checks and writes in one step; `LocalAdapter` implements it
* Added `PaperFake` and the `RefreshesPaperFakes` trait to define content inline in tests
* Added `paper:warm`, `paper:clear` and `paper:refresh` to manage the manifest, hooked into `optimize`
* Changed `belongsToPaper` and `hasManyPaper` to return a `PaperRelation`; call `getResults()` or eager load with `with`
* Changed `addGlobalScope` to throw `UnsupportedScopeException` for an Eloquent `Scope` instead of ignoring it
* Changed `fresh` to eager load the relations it is given
* Changed `toQuery`, `loadMin` and `loadAvg` on a `PaperCollection` to throw `UnsupportedCollectionMethodException`
* Changed `where`, `whereContains` and the date family to throw on an array, or on null with a comparison operator, instead of matching nothing
* Changed `where`, `orWhere` and `firstWhere` to take a `Closure` instead of any callable, like Eloquent
* Changed `orderBy`, `limit`, `offset`, `chunk`, `paginate`, `simplePaginate` and `whereBetween` to throw on invalid input like an unknown sort direction or a negative limit
* Changed `find` to throw `ContentPathNotFoundException` for a missing content directory, like `where`
* Changed `save` and `delete` to use `getFilePath` instead of probing every driver extension
* Changed `save` to throw `DuplicateSlugException` when a record is renamed onto a taken slug instead of returning false
* Changed `DriverContract` to require `bodyColumn()`, `bodySyntax()` and `body()`
* Changed `DriverContract::parse` to take the file contents instead of a path and return only plain values; an object throws `FileParseException`
* Changed Markdown frontmatter to throw when it is not a mapping and to write multi-line strings as literal blocks
* Improved scoped route model binding to resolve through any `PaperRelation`
* Optimized `where` and `orderBy` to skip building models when the columns have no cast, accessor or relation
* Optimized `where` and `whereIn` on `slug` to build only the matching records
* Removed `applyGlobalScopes` from `PaperQueryBuilder`
* Removed the deprecated `UnsupportedRouteBindingException`

## Version 1.22.0 (2026-11-26)
* Bumped `illuminate/*` to `^12.3|^13.0` to keep whole number floats in array-cast fields
* Bumped `symfony/yaml` to `^7.4.24|^8.1.12` to stop a small YAML file from exhausting memory through aliases
* Fixed whole number floats like `1.0` turning into integers in the `json` driver and array-cast fields
* Fixed `json:unicode`, `AsArrayObject`, `AsCollection`, `AsEnumArrayObject`, `AsEnumCollection` and `AsFluent` casts to read and write native structures

## Version 1.21.1 (2026-11-12)
* Bumped `symfony/yaml` to `^7.4.23|^8.1.11` to prevent a single YAML file from hanging the PHP process

## Version 1.21.0 (2026-11-03)
* Improved `findMany` to accept a collection of slugs, like Eloquent
* Improved `PaperRule::unique()->ignore()` to accept a model, like Laravel's `unique` rule
* Fixed `find`, `findOrFail` and `findMany` throwing `InvalidSlugException` for a null slug instead of finding nothing
* Fixed `fresh` and `refresh` loading another record when the slug was changed but not saved
* Fixed `hasManyPaper` on a model without a slug returning every record without a parent
* Fixed `paginate` and `simplePaginate` returning the last record for a negative page size; they now use the model page size
* Fixed `create` overwriting a record another process saved under the same slug at the same time
* Fixed `create` and `save` failing silently on Windows for a slug with a character Windows forbids in filenames, like `:`

## Version 1.20.0 (2026-10-22)
* Bumped `symfony/yaml` to `^7.4.18|^8.1.6` to prevent deeply nested YAML from crashing the PHP process
* Fixed unquoted YAML dates reading as a Unix timestamp, which `save` then wrote back into the file as a number; they now read as the date string
* Fixed `save` writing an empty Markdown body when `content` is a number; a body that is not text now throws
* Fixed `delete` removing the file of a model that was never saved or loaded
* Fixed `find` matching a slug written in another case on Windows and macOS
* Fixed `find('')` reading a file named `.md`
* Fixed `where`, `orderBy` and `pluck` calling a model method that shares its name with the column
* Fixed `where` and `whereIn` matching a string against another string that reads as the same number, or against `true`
* Fixed `whereNotRegexp` including a record the pattern failed to run on

## Version 1.19.0 (2026-09-29)
* Added scoped route model binding so `/authors/{author}/posts/{post}` resolves the child through the parent's `hasManyPaper` relation and 404s when it belongs to another parent
* Added `paper:validate` to check every content file parses and hydrates, catching malformed frontmatter and files a slug collision hides
* Added the `not like` operator to `where`
* Fixed Markdown files without frontmatter losing their body when it contains two `---` lines
* Fixed Markdown files saved with a byte order mark losing their frontmatter
* Fixed a content-only Markdown record that starts with `---` being read back as frontmatter
* Fixed the `json` and `yaml` drivers reading a list as a record instead of throwing
* Fixed `save` leaving `updated_at` empty or stale on `#[Timestamps]` models; it now holds the new file modification time
* Fixed `save` rewriting the file and firing `updating` and `updated` for an unchanged record
* Fixed `save` writing Windows line endings around a horizontal rule in a Markdown body
* Fixed `save` stripping the indentation from the first line of a Markdown body
* Fixed `save` writing an empty list as `{}` in Markdown and YAML files
* Fixed `save` refusing to rename a record when only the case of its slug changes on Windows and macOS
* Fixed `save` and `find` accepting a slug with a leading dot, which queries never list
* Fixed queries returning stale data for a file edited twice within one second or restored with an older modification time
* Fixed `count` applying `limit` and `offset` when the query has a where clause
* Fixed `exists` ignoring `limit` and `offset` when the query has no where clause
* Fixed `where` and `whereColumn` matching nothing for an unknown operator instead of throwing
* Fixed static `where`, `orWhere` and `firstWhere` rejecting a closure
* Fixed `whereLike` not matching across lines or by character in non-ASCII text
* Removed the `spatie/yaml-front-matter` dependency; frontmatter is now read with `symfony/yaml` directly

## Version 1.18.0 (2026-09-25)
* Added global scopes with `addGlobalScope` and `#[ScopedBy]`, applied to every query including `find` and route model binding; `fresh`, `refresh` and `PaperRule` skip them, like Eloquent
* Added `ScopeContract` for scope classes, because a Paper query does not run through Eloquent's builder
* Added `withoutGlobalScope` and `withoutGlobalScopes` to drop a scope for a single query
* Added an array form to `where` and `orWhere` for applying several conditions at once, e.g. `where([['status', '=', 'a'], ['x', '!=', 'b']])`
* Added dot-notation for `where`, `orderBy`, and aggregates to reach into nested frontmatter, e.g. `where('seo.title', 'x')`
* Added `whereColumn` and `orWhereColumn` to compare two frontmatter fields; both columns must share the same cast status, validated when the query is built
* Added `whereDate`, `whereMonth`, `whereDay`, and `whereYear`, plus their `or` variants, to query frontmatter dates
* Added `whereRegexp` and `whereNotRegexp`, plus `or` variants; regex patterns must carry their own delimiters and are validated when the query is built
* Added `getContentPath` so a model can resolve its content directory at runtime; a content path can now also be absolute
* Added `getFilePath` for the file a record is stored in, kept on the model so a `deleted` listener can still name it

## Version 1.17.0 (2026-09-15)
* Added a `yaml` driver for `.yaml` and `.yml` files, so data files can carry comments and multi-line strings
* Added `countBy` to count a column's distinct values, flattening array fields like `tags` and skipping null so a missing field adds no bucket
* Improved `#[ContentPath]`, `#[Driver]`, and `#[Timestamps]` to be read from a parent model instead of falling back to the defaults
* Fixed `where` and the methods built on it to read a two-argument call as a value, so `where('status', '!=')` no longer matches every record that has a status
* Fixed `where` matching nothing for an uppercase operator like `LIKE`
* Fixed `PaperRule::exists` passing when the input is an operator like `!=`
* Fixed `limit` to ignore a negative value instead of returning the last record
* Fixed `paginate` and `simplePaginate` returning records from the end for a page number below one
* Fixed `paginate` and `simplePaginate` to use the model's page size for a page size of zero instead of failing
* Fixed static query calls like `Post::orderBy()`, `Post::get()`, and local scopes querying a database table instead of the content files
* Fixed `newQuery` and `on` to throw `UnsupportedDatabaseQueryException` instead of querying a database table
* Fixed `save` to throw `FileSerializeException` for a value the driver cannot write instead of saving an empty file or null
* Fixed `save` to keep a record's file extension when its slug changes instead of switching to the driver's first extension
* Fixed `save` to keep the `UPDATED_AT` frontmatter field when the slug changes instead of stripping it
* Fixed `create` and `save` to throw `DuplicateSlugException` for a taken slug instead of overwriting the existing record

## Version 1.16.0 (2026-08-25)
* Changed `save` to read the slug after the saving and creating events, so a listener can set or rewrite it
* Changed `save` to return false when a record is renamed onto a slug another record holds, instead of overwriting it
* Improved `where` and `get` to keep the model type, so `Post::where('draft', true)->get()` is a collection of `Post`
* Fixed `save` to move the file when a record's slug changes; it wrote a second file and left the first behind
* Fixed `delete` to remove the file the record was loaded from, so a slug changed on the model no longer deletes another record
* Fixed `latest` and `oldest` to order by the model's `CREATED_AT` column instead of always `created_at`

## Version 1.15.0 (2026-07-30)
* Added `whereNotLike` and `orWhereNotLike`, the negated form of `whereLike`
* Added `unless`, the counterpart to `when`, running its callback when the value is falsy
* Fixed `where` to treat a column named after a PHP function, like `date`, as a column instead of a closure
* Fixed `where` and `orWhere` to bind `and` tighter than `or` like SQL; a chain mixing the two silently dropped matching records
* Fixed `where` with a null value to check the column for null, like Eloquent; it matched nothing before
* Fixed `find` to apply the query's pending `where` constraints, so a filtered query no longer returns an excluded record
* Fixed `whereBetween` and `whereNotBetween` to read the bounds by position like Laravel, so an array with string keys no longer raises a PHP error
* Fixed `save` writing null over an `array`, `json`, `object`, or `collection` field whose file value the cast could not read
* Fixed `#[Timestamps]` overwriting a frontmatter field with the file mtime when `UPDATED_AT` names a real field, and stripping that field from the file on save
* Fixed `JsonDriver` to leave forward slashes unescaped, so saving a record no longer rewrites every URL in the file
* Fixed `MarkdownDriver` to throw `FileParseException` for malformed frontmatter instead of a raw Symfony exception, so the error names the file

## Version 1.14.0 (2026-07-22)
* Improved the `laravel-paper-development` skill to cover lazy loading, route model binding, and driver extension order
* Optimized queries to list the content directory once instead of once per driver extension
* Fixed `#[Driver]` and `#[ContentPath]` to resolve on first use instead of when the model is instantiated

## Version 1.13.0 (2026-06-17)
* Added a benchmark suite (`composer bench`) measuring query performance across directory sizes
* Added `chunk` and `each` to process records in batches over the lazy iterator
* Added `firstOrNew` to return the first matching record or a new unsaved instance
* Added `findOr` and `firstOr` to run a callback when no record matches
* Added a key argument to `pluck` to key the results by a second column
* Improved `PaperRule` exists and unique messages to use Laravel's `validation` translation lines so they respect the app locale
* Improved unordered queries to return records in a stable slug order
* Optimized `paginate` and `simplePaginate` to read only the current page's files when the query has no `where` clause and isn't ordered by a frontmatter field
* Optimized `updated_at` to read each content file's modification time once instead of twice
* Fixed `whereNotBetween` to exclude records whose column is missing, matching `whereNotIn`

## Version 1.12.0 (2026-06-13)
* Added `min`, `max`, `sum`, `avg`, and `average` aggregate methods, skipping null and non-numeric values like SQL aggregates skip NULL
* Added route model binding so `{model}` and `{model:field}` resolve the matching record; scoped child bindings now throw `UnsupportedRouteBindingException`
* Added Laravel Boost skill `laravel-paper-development` to give AI agents Paper-specific guidance
* Optimized queries to read each content file's modification time once instead of twice
* Fixed multi-column `orderBy` to treat the first column as primary and later columns as tiebreakers, matching Eloquent
* Fixed queries returning a duplicate record when one slug exists under multiple driver extensions
* Fixed `whereIn` and `whereNotIn` to compare loosely like `where`, so `'1'` matches an integer `1` read from frontmatter

## Version 1.11.0 (2026-06-04)
* Added `#[Timestamps]` attribute to expose a model's file modification time as `updated_at`; `created_at` stays a frontmatter field
* Added `retrieved` model event, fired for each model a query returns and skipped on `count`, `exists`, `pluck`, and bulk `delete`
* Added bulk `update` to set values across all matching records
* Added `findMany` for loading multiple records by slug in one call
* Added `orderByDesc` as a descending order shortcut
* Improved `FileModificationCache` with an in-process memo to avoid repeated cache lookups within the same request
* Improved `MarkdownDriver` serialization to keep nested frontmatter in block style for cleaner diffs
* Fixed `MarkdownDriver` to omit the frontmatter block for content-only models instead of writing an empty `{  }` block

## Version 1.10.0 (2026-05-22)
* Added support for query scopes declared with Laravel's `#[Scope]` attribute, including protected methods
* Added support for the `#[CollectedBy]` attribute so queries return the model's custom collection
* Added `create` for saving a new record from an attribute array
* Added `firstOrCreate` to return the first matching record or create it
* Added `updateOrCreate` to update the first matching record or create it
* Added `saveQuietly` to persist a record without firing model events
* Added `deleteQuietly` to delete a record without firing model events
* Fixed `array`, `json`, `object`, and `collection` casts so they read from and write to flat files as native structures

## Version 1.9.0 (2026-05-20)
* Added `DriverRegistry` so custom drivers can be registered with `register()`
* Added `PaperException` interface implemented by all package exceptions
* Added a column argument to `PaperUniqueRule::ignore` for excluding a record by a column other than the slug
* Added `simplePaginate` to paginate without counting every record, reading only the rows the page needs
* Added `inRandomOrder` for returning records in random order
* Added `value` for reading a single column from the first match
* Added `firstWhere` to fetch the first record matching a where condition
* Added `when` for applying query clauses conditionally
* Added `whereAny`, `orWhereAny`, `whereAll`, and `orWhereAll` for matching a value across multiple columns
* Added `whereLike` and `orWhereLike` with an optional case-sensitive flag, matching Laravel semantics
* Fixed `delete` to mark the model as no longer existing, matching Eloquent
* Fixed path traversal in `find`, `save`, and `delete` by validating the slug is a single safe filename segment
* Fixed `save` to accept "0" as a slug instead of rejecting it as empty
* Fixed `save` to create the content directory when it is missing instead of failing silently
* Fixed `save` to overwrite the existing file's extension on update instead of writing a duplicate `.md` next to a `.markdown`
* Fixed `save` to sync model state so `isDirty`, `wasChanged`, and `wasRecentlyCreated` are correct afterward

## Version 1.8.0 (2026-04-23)
* Documented ignored Eloquent-parity parameters on `all`, `find`, `findOrFail`, and `fresh`
* Documented that `lazy` lists files up front
* Documented that `hasManyPaper` reads every related file on each call
* Fixed file discovery for drivers with multiple extensions on musl libc (Alpine) containers
* Fixed `where` comparison operators to exclude null fields, matching SQL semantics
* Fixed `save` to write atomically via temp file + rename
* Fixed `paginate` to resolve current page and path via `Paginator`

## Version 1.7.0 (2026-04-08)
* Added `exists` and `doesntExist` static methods to the Paper trait
* Optimized `count` to skip file parsing when no where clauses are applied
* Optimized `exists` and `doesntExist` to short-circuit on first match

## Version 1.6.0 (2026-04-01)
* Added `sole` query method for retrieving exactly one record
* Optimized `first` to use early termination on unordered queries
* Fixed `lazy` to pass callable instead of instantiated generator

## Version 1.5.0 (2026-03-27)
* Added scope support via `__call` on `PaperQueryBuilder`
* Added `belongsToPaper` for O(1) relationship lookups
* Added `hasManyPaper` for one-to-many relationships

## Version 1.4.0 (2026-03-19)
* Added `lazy` method for memory-efficient iteration with `LazyCollection`
* Added `PaperRule` validation with `exists` and `unique` rules for Paper models
* Added `fresh` and `refresh` methods for reloading models from file
* Optimized cache layer to eliminate redundant lookups

## Version 1.3.0 (2026-03-19)
* Added bulk `delete` on query builder
* Added `exists` and `doesntExist` query methods

## Version 1.2.1 (2026-03-19)
* Fixed two-argument `where` with string values not working correctly

## Version 1.2.0 (2026-03-19)
* Added `where(closure)` and `orWhere(closure)` for grouped conditions
* Added `whereContains` and `orWhereContains` for array column filtering
* Added `whereNull`, `orWhereNull`, `whereNotNull` and `orWhereNotNull` for null checks
* Added `whereBetween`, `orWhereBetween`, `whereNotBetween` and `orWhereNotBetween` for range queries
* Added `latest` and `oldest` ordering shortcuts
* Added `firstOrFail` query method
* Added `paginate` for pagination support

## Version 1.1.0 (2026-03-19)
* Added `count`, `pluck`, `orWhere`, `whereIn`, `orWhereIn`, `whereNotIn` and `orWhereNotIn` query methods
* Added `save` and `delete` methods for write support
* Added model events (`creating`, `created`, `updating`, `updated`, `saving`, `saved`, `deleting` and `deleted`)

## Version 1.0.0 (2026-03-18)
* Initial release
