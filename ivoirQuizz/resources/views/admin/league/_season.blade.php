{{-- Saison : joueurs et groupes par division, puis liste des groupes. Attend $divisions et $groups. --}}
<div class="grid gap-6 lg:grid-cols-3">
 <div class="card overflow-hidden">
  <table class="table-base">
   <thead><tr><th>Division</th><th class="text-right">Groupes</th><th class="text-right">Joueurs</th></tr></thead>
   <tbody class="divide-y divide-slate-100">
    @foreach ($divisions as $row)
     <tr>
      <td class="font-medium text-slate-900">{{ $row['division']->label() }}</td>
      <td class="text-right tabular-nums">{{ $row['groups'] }}</td>
      <td class="text-right tabular-nums">{{ $row['players'] }}</td>
     </tr>
    @endforeach
   </tbody>
  </table>
 </div>
 <div class="card overflow-hidden lg:col-span-2">
  <table class="table-base">
   <thead><tr><th>Groupe</th><th>Division</th><th class="text-right">Joueurs</th><th class="text-right">Meilleur total</th><th></th></tr></thead>
   <tbody class="divide-y divide-slate-100">
    @forelse ($groups as $group)
     <tr>
      <td class="font-medium text-slate-900">#{{ $group->id }}</td>
      <td>{{ $group->division->label() }}</td>
      <td class="text-right tabular-nums">{{ $group->players_count }} / {{ $group->size }}</td>
      <td class="text-right tabular-nums">{{ (int) $group->players_max_points }}</td>
      <td class="text-right"><a href="{{ route('admin.league.groups.show', $group) }}" class="btn btn-ghost btn-sm">Détail</a></td>
     </tr>
    @empty
     <tr><td colspan="5"><x-admin.empty message="Aucun groupe : personne n’a encore joué cette saison." /></td></tr>
    @endforelse
   </tbody>
  </table>
 </div>
</div>
@if ($groups)<div class="mt-4">{{ $groups->links() }}</div>@endif
