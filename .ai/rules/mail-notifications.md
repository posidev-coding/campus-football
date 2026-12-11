---
paths:
  - 'resources/views/mail/**,resources/views/vendor/mail/**,app/Notifications/**'
---

# Mail Notifications

## A Markdown autolink vanishes from a mail's plain-text part
The text layout runs the body through strip_tags, so a URL in angle brackets (`<https://…>`) is a tag to it and disappears from the plain-text part whole, while the HTML part looks fine. Write a link the reader is meant to copy or forward with `<x-mail::plain-link :url>`, which has an html and a text variant. Assert on getTextBody(), not only getHtmlBody(): the bowl opening was built with a "share this link" line that had nothing under it in the text part, and only a test that read that part caught it.
