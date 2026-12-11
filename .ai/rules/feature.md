---
paths:
  - 'resources/views/livewire/verify-callout.blade.php,tests/Feature/SearchLockedPropertiesTest.php'
---

# Feature

## verify-callout's properties stay unlocked
The callout is mounted on a signed-out Home, and SearchLockedPropertiesTest pins the EXACT set of locked names a per-property probe of that page trips (the CFB-122 production fingerprint). A `#[Locked]` on any component rendered there changes the fingerprint and fails two tests. `bodyKey`, `bodyReplace`, `dismissable` and `class` are display-only, escaped, and a forged value changes the forger's own row and nothing else: leave them plain. `bodyReplace` exists for the bowl screen's band, which names its deadline; every other host passes nothing.
