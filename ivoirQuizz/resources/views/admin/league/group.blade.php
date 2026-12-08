@extends('admin.layouts.app')
@section('title', 'Groupe de Ligue')
@section('content')
@php($closed = ! $group->season->isActive())
<x-admin.page-header
 title="Groupe #{{ $group->id }} · {{ $group->division->label() }}"
 subtitle="{{ $players->count() }} / {{ $group->size }} joueurs · {{ $up }} montée(s), {{ $down }} descente(s){{ $closed ? ' · saison clôturée' : ' avec l’effectif actuel' }}"
 :back="$closed ? route('admin.league.seasons.show', $group->season) : route('admin.league.index')" />
<div class="card overflow-hidden">
 <div class="overflow-x-auto">
  <table class="table-base">
   <thead><tr><th class="w-16">Rang</th><th>Joueur</th><th class="text-right">Points</th><th>{{ $closed ? 'Résultat' : 'Zone' }}</th></tr></thead>
   <tbody class="divide-y divide-slate-100">
    @forelse ($players as $index => $player)
     @php($rank = $closed ? ($player->final_rank ?? $index + 1) : $index + 1)
     <tr>
      <td class="font-semibold text-slate-500 tabular-nums">{{ $rank }}</td>
      <td>
       @if ($player->user)
        <a href="{{ route('admin.users.show', $player->user_id) }}" class="font-medium text-slate-900 hover:text-brand-600">{{ $player->user->publicName() }}</a>
       @else
        <span class="text-slate-400">Compte supprimé</span>
       @endif
      </td>
      <td class="text-right tabular-nums">{{ $player->points }}</td>
      <td>
       @if ($closed)
        @switch($player->outcome)
         @case('promoted') <x-admin.badge color="green">Promu → {{ $player->to_division?->label() }}</x-admin.badge> @break
         @case('relegated') <x-admin.badge color="red">Relégué → {{ $player->to_division?->label() }}</x-admin.badge> @break
         @default <x-admin.badge>Maintenu</x-admin.badge>
        @endswitch
       @elseif ($rank <= $up)
        <x-admin.badge color="green">Montée</x-admin.badge>
       @elseif ($rank > $players->count() - $down)
        <x-admin.badge color="red">Descente</x-admin.badge>
       @else
        <span class="text-slate-400">—</span>
       @endif
      </td>
     </tr>
    @empty
     <tr><td colspan="4"><x-admin.empty message="Aucun joueur dans ce groupe." /></td></tr>
    @endforelse
   </tbody>
  </table>
 </div>
</div>
@endsection
