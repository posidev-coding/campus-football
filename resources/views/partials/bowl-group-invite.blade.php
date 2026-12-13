{{-- A Bowl Group's invite. Expects $group and $open. --}}
{{-- The group's name IS the row over its link, open: a group
     is only worth having with people in it.

     No templates: InviteTemplates is the weekly pitch (the
     spread, a weekly deadline) and says nothing true about
     a Bowl Group. Link, share sheet, code and QR only. The
     key remounts it per group, because the link is in its
     Alpine scope and a morph would keep the last one's. --}}
<div wire:key="bowl-group-{{ $group->id }}" data-bowl-group="{{ $group->code }}">
    <x-invite-panel
        :url="route('bowl.group', ['code' => $group->code])"
        :code="$group->code"
        :title="$group->name"
        :heading="$group->name"
        :hint="App\Support\Voice::line('bowl.groups.invite')"
        :share-text="App\Support\Voice::line('bowl.pitch_group', ['group' => $group->name])"
        :open="$open"
        :templates="[]"
    />
</div>
