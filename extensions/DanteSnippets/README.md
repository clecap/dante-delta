# DanteSnippets

DanteSnippets lets authors mark a passage of an article as a *snip*. The wiki keeps a copy of each snip in the `Snip:` namespace,
where it can be shown as an author-controlled preview, for example when hovering over a link (see "Consuming Snips").

## Producing Snips

Snips are written inside a normal article page with the `<snip>` tag:

```
<snip>This text is rendered here as usual and also stored as Snip:<title of this page>.</snip>
<snip t="Other name">Stored as Snip:Other name.</snip>
```

| Attribute  | Effect in the article |
|------------|-----------------------|
| *(none)*   | content is shown as normal wikitext |
| `t="name"` | the copy is stored as `Snip:name` instead of `Snip:<title of this page>` |
| `c`        | content is shown in a collapsible block, initially open |
| `e="text"` | content is collapsed; only `text` (wikitext) and an expand marker are shown; `e=""` shows only the marker |

How the copy is stored:

* When a logged-in user causes the page to be rendered (saving, previewing, or viewing a version not in the parser cache), a job is queued
  that saves the content as the page `Snip:<name>`, in the name of that user, as a bot edit hidden from Recent Changes.
* No job is queued for anonymous users, for requests from DantePresentations endpoints, or if `Snip:<name>` already holds exactly this content.
* The copy appears once the job has run. With `$wgJobRunRate > 0` (DanteWiki: 10) MediaWiki runs queued jobs at the end of ordinary page requests,
  so the copy normally exists after the next page view. `php maintenance/run.php runJobs` runs pending jobs immediately, e.g. for debugging.
* Pages in the `Snip:` namespace cannot be created or edited by hand; they always reflect their `<snip>` source.
  To change a snip, edit the article containing the `<snip>` tag.

Planned, not implemented: an attribute making the snip invisible in the article; removing a `Snip:` page when its source is deleted.

## Consuming Snips

* When hovering over a link to a normal article page where there exists a snip page with identical title, the snip is shown.
* When hovering over a link to a snip page, the snip is shown.


