Task 1: I need a tag hook function which does this:

1. It uses a a tag <snip> ... </snip>
2. Everything inside of <snip> is rendered normal but goes inside of a <div> wrapper with class dante-snip.

<snip> may have these attributes:
  visible:    Indicates that the render result inside of snip is visible in the original page containing the <snip>  
  invisible   Indicates that the render result inside of snip is invisible in the original page containing the <snip>  
  collapsed   Indicates tha the render result is collapsible, for example by a <summary><details> HTML construction.



Hovering does not work in the DantePresentation based previews while editing.

Parsifal parts are shown too small when they are inside of a <snip> and they scale badly when the snip is resized.
Parsifal parts come with a dotted boundary when they are inside of <snip>.

Test: What when there are several <snip> inside of a page.

Does the Snip: mechanism work? And, after all, is it really needed? Probably not and we could save a namespace.

Have a Sidebar UI flag which turns hovers off, siwthces them to at-most-one snip shown / multiple snips allowed.

im one or zero snip mode zeigen wir keine menu-bar im snip (UND: ev auch keinen close button,
wir handhaben das dann so wie in der Wikipedia))



Merge DanteSnippets into DanteLinks.

To be able to edit the <snip invisible> we must be able to see it in the DantePresentation preview.