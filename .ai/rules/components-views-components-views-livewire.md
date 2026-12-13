---
paths:
  - 'resources/views/livewire/bowl.blade.php,resources/views/components/bowl-hero.blade.php,resources/views/components/pickem-teaser.blade.php,resources/views/livewire/home.blade.php,resources/views/livewire/bowl-home.blade.php,resources/views/components/bowl-scene.blade.php'
---

# Components Views Components Views Livewire

## Who tops a bowl screen, and Home is a different page while the bowl is open
Each bowl screen opens on exactly one band of night: `x-bowl-hero` on /bowls's door states (title, eyebrow, fact pills read off the slate, never invented), `x-bowl-bar` on a seated screen, `x-bowl-scene` on Home. The band's title is a `<p>`; the h1 stays sr-only, and whichever line repeats it is aria-hidden. Snow falls only inside a band.
While `Bowl::isOpen()`, livewire/home renders `<livewire:bowl-home />` and NOTHING else: no teaser, chips, onboarding, tour or rail. Add bowl things to bowl-home, regular-season things to the other branch, and never a third mix. Its order: scene with lights and one headline, ONE button, the Stocking Stuffer Bowl Challenge card, confirm band, Up next, its standings, private groups, quiet links. For a seated reader the lights STICK (`x-bowl-scene sticky`): the string is a sibling of the scene, because a scene clips and a stuck box inside it never sticks. Up next's ids are locked at mount and the headline keeps two lines of room, so no tap moves a card. Reading Home seats nobody; the first pick does. `x-pickem-teaser` is regular season only.
