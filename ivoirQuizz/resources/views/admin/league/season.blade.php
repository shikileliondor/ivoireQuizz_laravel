@extends('admin.layouts.app')
@section('title', 'Saison de Ligue')
@section('content')
<x-admin.page-header
 title="Saison du {{ $season->starts_at->format('d/m/Y') }} au {{ $season->ends_at->format('d/m/Y') }}"
 subtitle="{{ $season->isActive() ? 'En cours' : 'Clôturée le '.$season->closed_at?->format('d/m/Y à H:i').($season->closed_by === 'admin' ? ' (bouton admin)' : ' (automatique)') }}"
 :back="route('admin.league.index')" />
@include('admin.league._season')
@endsection
