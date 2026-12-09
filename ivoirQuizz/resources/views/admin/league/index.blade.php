@extends('admin.layouts.app')
@section('title', 'Ligue')
@section('content')
<x-admin.page-header title="Ligue" subtitle="Saisons d’une semaine (lundi 00:00 → dimanche 23:59:59, heure d’Abidjan), en groupes de joueurs d’une même division : Bronze, Argent, Or, Diamant." />

<form method="POST" action="{{ route('admin.league.settings') }}" class="grid max-w-5xl gap-6 lg:grid-cols-2">
 @csrf @method('PUT')
 <section class="card space-y-5 p-6">
  <div><h2 class="font-semibold text-slate-900">Visibilité et groupes</h2><p class="text-sm text-slate-500">Les comptes invités ne jouent pas en Ligue. Un groupe déjà ouvert garde sa taille.</p></div>
  <x-admin.checkbox name="league_enabled" label="Ligue visible" hint="Décochée : l’app masque la Ligue et ses routes sont fermées (league_disabled)." :checked="$settings['league_enabled']" />
  <x-admin.input name="league_group_size" label="Taille des groupes" type="number" min="2" max="100" :value="$settings['league_group_size']" required />
  <x-admin.input name="league_promotion_count" label="Promus par groupe" type="number" min="0" max="100" :value="$settings['league_promotion_count']" required hint="Les premiers du classement montent d’une division (sauf en Diamant)." />
  <x-admin.input name="league_relegation_count" label="Relégués par groupe" type="number" min="0" max="100" :value="$settings['league_relegation_count']" required hint="Les derniers descendent (sauf en Bronze). Groupe incomplet : nombres réduits en proportion." />
 </section>
 <section class="card space-y-5 p-6">
  <div><h2 class="font-semibold text-slate-900">Parties et points</h2><p class="text-sm text-slate-500">Un seul chrono pour toute la partie, rallongé à chaque bonne réponse. Copiés dans chaque nouvelle partie. Le serveur vérifie les réponses et le temps.</p></div>
  <x-admin.input name="league_questions_per_game" label="Questions par partie" type="number" min="1" max="30" :value="$settings['league_questions_per_game']" required />
  <x-admin.input name="league_start_seconds" label="Chrono de départ (secondes)" type="number" min="5" max="120" :value="$settings['league_start_seconds']" required hint="Pour toute la partie. À 0, la partie s’arrête et les questions restantes comptent fausses." />
  <x-admin.input name="league_bonus_seconds" label="Secondes ajoutées par bonne réponse" type="number" min="0" max="60" :value="$settings['league_bonus_seconds']" required hint="Mauvaise réponse : rien n’est retiré en plus du temps passé." />
  <x-admin.input name="league_points_per_correct" label="Points par bonne réponse" type="number" min="0" max="1000" :value="$settings['league_points_per_correct']" required />
  <x-admin.input name="league_points_per_second" label="Points par seconde restante" type="number" min="0" max="100" :value="$settings['league_points_per_second']" required hint="À la fin, seulement si le joueur a répondu à toutes les questions avant la fin du chrono." />
  <x-admin.input name="league_hint_pause_seconds" label="Pause du chrono pendant un indice (secondes)" type="number" min="0" max="30" :value="$settings['league_hint_pause_seconds']" required hint="Prix de l’indice et activation : réglages des aides (comme les autres modes). « Passer » est gratuit en Ligue : la question revient en fin de partie." />
 </section>
 <div class="flex justify-end lg:col-span-2"><button class="btn btn-primary" type="submit">Enregistrer</button></div>
</form>

<section class="mt-10">
 <div class="mb-4 flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
  <div>
   <h2 class="text-lg font-semibold text-slate-900">Saison en cours</h2>
   @if ($season)
    <p class="text-sm text-slate-500">Du {{ $season->starts_at->format('d/m/Y H:i') }} au {{ $season->ends_at->format('d/m/Y H:i:s') }}
     @if ($season->ends_at->isPast()) · <span class="font-medium text-amber-700">terminée, clôture à la prochaine tâche planifiée</span> @endif
    </p>
   @endif
  </div>
  @if ($season)
   <form method="POST" action="{{ route('admin.league.close') }}" data-confirm="Clôturer la saison maintenant ? Les montées et descentes sont appliquées tout de suite et une nouvelle saison commence. Cette action est irréversible.">
    @csrf
    <button class="btn btn-danger" type="submit">Clôturer la saison maintenant</button>
   </form>
  @endif
 </div>
 @if ($season)
  @include('admin.league._season')
 @else
  <div class="card"><x-admin.empty message="Aucune saison en cours. Elle s’ouvre à la première partie de Ligue de la semaine." /></div>
 @endif
</section>

<section class="card mt-10 overflow-hidden">
 <header class="border-b border-slate-100 px-5 py-3">
  <h2 class="text-sm font-semibold text-slate-900">Saisons passées</h2>
 </header>
 <div class="overflow-x-auto">
  <table class="table-base">
   <thead><tr><th>Période</th><th>Clôture</th><th class="text-right">Groupes</th><th class="text-right">Joueurs</th><th class="text-right">Promus</th><th class="text-right">Relégués</th><th></th></tr></thead>
   <tbody class="divide-y divide-slate-100">
    @forelse ($history as $past)
     <tr>
      <td class="whitespace-nowrap">{{ $past->starts_at->format('d/m/Y') }} → {{ $past->ends_at->format('d/m/Y') }}</td>
      <td class="whitespace-nowrap text-slate-500">{{ $past->closed_at?->format('d/m/Y H:i') }} · {{ $past->closed_by === 'admin' ? 'bouton admin' : 'automatique' }}</td>
      <td class="text-right tabular-nums">{{ $past->groups_count }}</td>
      <td class="text-right tabular-nums">{{ $past->players_count }}</td>
      <td class="text-right tabular-nums text-emerald-700">{{ $past->promoted_count }}</td>
      <td class="text-right tabular-nums text-red-700">{{ $past->relegated_count }}</td>
      <td class="text-right"><a href="{{ route('admin.league.seasons.show', $past) }}" class="btn btn-ghost btn-sm">Voir</a></td>
     </tr>
    @empty
     <tr><td colspan="7"><x-admin.empty message="Aucune saison terminée pour le moment." /></td></tr>
    @endforelse
   </tbody>
  </table>
 </div>
</section>
<div class="mt-4">{{ $history->links() }}</div>
@endsection
