---
paths:
  - 'app/Console/Commands/PublishSlatesCommand.php,app/Console/Commands/OpenLobbiesCommand.php,app/Jobs/SpawnSuccessorRoom.php,app/Support/PickemPreflight.php,app/Support/Bowl.php,tests/PickemFixtures.php'
---

# Jobs Support Support

## The weekly pick'em goes dark on postseasonInView(), and the shared fixture keeps a later final week
Bowl pick'em slice 2 (2026-12-07). pickem:publish-slates, pickem:open-lobbies and SpawnSuccessorRoom no-op while CfbCalendar::postseasonInView() is true (the regular season's final week onward), and PickemPreflight reports its four weekly rows (rooms, flavors, groups, lines) as "Dark for the postseason". One gate: never phase() alone (it reads Regular through Army–Navy week) and never a date. /picks, /lobby and the clubhouse bowl card ask App\Support\Bowl::isOpen() = config('cfb.bowl_open') AND that same gate; the redirect is temporary, never a 301, and runs before the EnterPicks stamp.

Trap: SeasonFactory dates every season, so a test season holding ONE week makes that week its final week and the whole weekly cadence goes dark under test. pickemSeasonWeek() therefore also creates week 15 (Dec 6–12); FactoryFixturesTest pins that the shared fixture is out of the postseason's view. A fixture that needs Army–Navy week deletes the later weeks explicitly (WeeklyGoesDarkTest::armyNavyWeek). phpunit.xml pins BOWL_OPEN=false.
