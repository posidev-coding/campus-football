---
paths:
  - 'app/Support/Bowl.php,app/Models/Group.php,app/Models/Contest.php,app/Support/Seats.php,tests/PickemFixtures.php'
---

# Models Support

## The bowl house is the group that owns the Bowl contest; never find it by kind
Since bowl slice 5 (2026-12-08) two things share Group::KIND_BOWL: the bowl house and every Bowl Group (a name, a code, members, no contest). The house is the group that OWNS the season's Bowl contest, and that answer has one name: Contest::scopeBowlHouse / Group::scopeBowlHouse($year) / Bowl::house(). BuildBowlSlate and the bowlHouse() fixture read it. A `where('kind', 'bowl')->first()` returns whichever bowl-kind row is oldest, which is a Bowl Group as soon as one is created before the house; BowlGroupsTest pins that case. Bowl Groups are Group::scopeBowlGroups(). Neither is a weekly group: Seats and PickemPulse read $user->groups()->weekly(), and the clubhouse redirects a bowl-kind group to /bowls or /bowls/{code} AFTER its seat check (the redirect names the code).
