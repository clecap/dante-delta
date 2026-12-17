
I need to extend the DanteInbox extension by adding an import / export / publish / subscribe feature.

The data transfer is handled by a separate docker image which has the following interface:

We have a file system mounted at path /transfer.


A user can publish an article. The user does so by saving the article in a form that it has status PUBLISHED.

An article has the status of PUBLISHED if
* it is in namespace Main  AND
* it is in category [[Category:Public]] AND
* it satisfies at least one of the two criteria
** it is in one or more categories of the form [[Category:Channel-<NAME>]] where <NAME> is a string identifier suitable to be in a title of a mediawiki article
** it is in one or more categories of the form [[Category:Topic-<NAME>]] where <NAME> is a string identifier suitable to be in a title of a mediawiki article

Whenever an article is saved and has the status PUBLISHED then the article is exported as file in the traditional XML export format
and placed into directory /transfer/published. 

SPECIAL PROBLEM:
An article which is exported can have various dependencies which might not be met by the importing mediawiki.
Therefore we have to sanitize the article before exporting it.

Sanitizing comprises the following steps:
* Used Parsifal templates
* Used templates
* Attaching time stamps and author ids / orcids
* Attaching MACs to prevent modification.  As later proof of ownership

***** IDEA: Parsifal and parser must establish page properties: The hash value of files which are included / used / employed as templates
together with a mapping from the hash value to the original local file name - and this is appended upon save of the file.
Only has to be done for PUBLISHED files.
Templates are exported via their hash value.





Problems when exporting articles which later should be imported again:
* Lua modules
* Categories
* Redirects
* User Name collisions
* Loss of article history
* Different content models
* Semantic Media Wiki properties in the article
* Cargo table and field names.
* JSON data on the page
* and more.



A user can subscribe to a topic and/or channel.
as result of this metadata is palced into /transfer and the mover docker has to ensure that the
subscribed articles eventually are delivered into /transfer/import in proper form together with
metadata and employed dependencies and templates.



** IDEA: We could place the template stuff into a separate slot of the page whenever pages are meant for export.
We could place into a separate slot an exportable version of the page which does not contain the entire template all
the time but a sanitized version (export ready version) of the page.


IMPORT MECHANISM:

Every once in a while the wiki system checks the directory /transfer/import and imports the articles
in this directory.

SOMEWHERE a rewrite of the template names must take place. Where???









