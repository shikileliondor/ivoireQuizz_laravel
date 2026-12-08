@extends('site.layout')

@section('content')
    {{-- Accroche --}}
    <section class="relative overflow-hidden border-b border-stone-200/70 bg-white">
        <div class="relative mx-auto grid max-w-6xl items-center gap-12 px-4 py-14 sm:px-6 md:py-20 lg:min-h-[42rem] lg:grid-cols-[1.08fr_.92fr] lg:gap-16">
            <div>
                <p class="inline-flex items-center gap-2 rounded-full bg-sand px-3 py-1.5 text-xs font-semibold tracking-wide text-stone-700 ring-1 ring-stone-200">
                    <span class="flex h-2.5 w-4 overflow-hidden rounded-[2px]" aria-hidden="true"><span class="w-1/3 bg-brand-500"></span><span class="w-1/3 bg-white ring-1 ring-stone-200 ring-inset"></span><span class="w-1/3 bg-ci-500"></span></span>
                    Pensé et créé pour la Côte d’Ivoire
                </p>
                <h1 class="mt-6 max-w-2xl font-display text-[2.7rem] leading-[1.03] font-extrabold tracking-tight text-ink sm:text-6xl">
                    La Côte d’Ivoire se découvre aussi en <span class="text-brand-500">jouant.</span>
                </h1>
                <p class="mt-6 max-w-xl text-lg leading-relaxed text-stone-600 sm:text-xl">
                    Explorez les régions, testez votre culture et progressez de ville en ville avec Effobi, votre compagnon de jeu.
                </p>
                <div class="mt-9 flex flex-wrap items-center gap-4">
                    @include('site.partials.play-button')
                    <a href="#jeu" class="btn btn-ghost bg-white py-3">Voir comment ça marche</a>
                </div>
                <ul class="mt-9 flex flex-wrap gap-x-6 gap-y-3 text-sm font-semibold text-stone-600" aria-label="Points forts">
                    @foreach (['Culture ivoirienne', 'Défis entre amis', 'Progression sauvegardée'] as $benefit)
                        <li class="flex items-center gap-2">
                            <span class="flex size-5 items-center justify-center rounded-full bg-ci-50 text-ci-700" aria-hidden="true">✓</span>
                            {{ $benefit }}
                        </li>
                    @endforeach
                </ul>
            </div>

            {{-- Effobi, mascotte de l’application --}}
            <div class="relative mx-auto w-full max-w-[29rem]" aria-label="Effobi, la mascotte d’IvoireQuiz">
                <div class="overflow-hidden rounded-[2.5rem] bg-brand-50 px-6 pt-8 shadow-xl shadow-brand-900/10 ring-1 ring-brand-200/70 sm:px-10">
                    <div class="flex items-center justify-between gap-4">
                        <div>
                            <p class="text-xs font-bold tracking-widest text-brand-700 uppercase">Votre guide</p>
                            <p class="mt-1 font-display text-2xl font-extrabold text-ink">Voici Effobi</p>
                        </div>
                        <img src="{{ asset('images/app_icon.png') }}" alt="" class="size-14 rounded-2xl bg-white object-cover shadow-sm ring-1 ring-brand-200">
                    </div>
                    <img src="{{ asset('images/effobi_victoire.png') }}" alt="Effobi célèbre une victoire" class="mx-auto mt-2 h-auto max-h-[28rem] w-auto object-contain" fetchpriority="high">
                </div>
                <div class="absolute -right-2 bottom-8 rounded-2xl bg-ci-600 px-4 py-3 text-white shadow-lg sm:-right-6 sm:bottom-14">
                    <p class="text-[11px] font-bold tracking-wider text-ci-100 uppercase">Bonne réponse</p>
                    <p class="mt-0.5 font-display text-lg font-extrabold">+20 XP</p>
                </div>
            </div>
        </div>
    </section>

    {{-- Boucle de jeu --}}
    <section id="jeu" class="scroll-mt-20 bg-white py-20 sm:py-24">
        <div class="mx-auto max-w-6xl px-4 sm:px-6">
            <div class="max-w-3xl">
                <p class="text-sm font-semibold tracking-widest text-brand-600 uppercase">Le jeu</p>
                <h2 class="mt-3 font-display text-3xl font-extrabold tracking-tight text-ink sm:text-4xl">Choisissez votre façon de jouer.</h2>
                <p class="mt-5 text-lg leading-relaxed text-stone-600">
                    Envie d’explorer, de jouer vite, de choisir un thème ou de défier d’autres joueurs ? IvoireQuiz propose plusieurs modes pour varier les parties.
                </p>
            </div>

            <div class="mt-12 grid gap-px overflow-hidden rounded-3xl bg-stone-200 ring-1 ring-stone-200 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ([
                    ['map', 'Campagne', 'Parcourez la carte de la Côte d’Ivoire, progressez de ville en ville, terminez les niveaux et affrontez les boss régionaux.'],
                    ['clock', 'Mode Chrono', 'Répondez avant la fin du temps imparti à chaque question. Rapidité et bonnes réponses font monter votre score.'],
                    ['tag', 'Quiz par catégorie', 'Choisissez le thème qui vous plaît et testez vos connaissances avec une sélection de questions dédiées.'],
                    ['sparkles', 'Quiz du jour', 'Retrouvez chaque jour une nouvelle sélection de questions et gagnez le bonus quotidien en la terminant.'],
                    ['trophy', 'Ligue', 'Jouez chaque semaine dans un groupe, marquez des points et défendez votre place pour monter de division.'],
                    ['users', 'Défis entre amis', 'Invitez un ami et répondez chacun aux mêmes dix questions pour découvrir qui réalise le meilleur score.'],
                ] as [$icon, $title, $text])
                    <article class="bg-white p-7">
                        <span class="inline-flex size-11 items-center justify-center rounded-xl {{ $loop->even ? 'bg-ci-50 text-ci-600' : 'bg-brand-50 text-brand-600' }}">
                            <x-admin.icon :name="$icon" class="size-6" />
                        </span>
                        <h3 class="mt-4 text-lg font-bold text-ink">{{ $title }}</h3>
                        <p class="mt-2 leading-relaxed text-stone-600">{{ $text }}</p>
                    </article>
                @endforeach
            </div>

            <div class="mt-8 flex flex-col gap-5 rounded-3xl border border-ci-100 bg-ci-50 p-6 sm:flex-row sm:items-center sm:justify-between sm:px-8">
                <div class="max-w-2xl">
                    <h3 class="font-display text-xl font-extrabold text-ink">Continuez même sans connexion.</h3>
                    <p class="mt-1.5 leading-relaxed text-stone-600">La campagne, le lancement rapide et le quiz du jour peuvent être joués hors ligne. Vos parties sont synchronisées au retour du réseau.</p>
                </div>
                <p class="shrink-0 text-sm font-bold text-ci-700">Jouez où vous voulez</p>
            </div>
        </div>
    </section>

    {{-- Fonctionnalités --}}
    <section class="py-20 sm:py-24">
        <div class="mx-auto max-w-6xl px-4 sm:px-6">
            <div class="max-w-2xl">
                <p class="text-sm font-semibold tracking-widest text-ci-600 uppercase">Et bien plus</p>
                <h2 class="mt-3 font-display text-3xl font-extrabold tracking-tight text-ink sm:text-4xl">De quoi revenir jouer chaque jour.</h2>
            </div>

            <div class="mt-12 grid gap-px overflow-hidden rounded-3xl bg-stone-200 ring-1 ring-stone-200 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ([
                    ['bolt', 'Série quotidienne', "Jouez chaque jour pour faire grandir votre série. Une protection peut sauver un jour manqué."],
                    ['shield', 'Vies', 'Les vies permettent de tenter les niveaux de la campagne et se rechargent automatiquement avec le temps.'],
                    ['gift', 'Coffres', 'Un boss vaincu ou une partie très réussie peut vous rapporter un coffre à ouvrir.'],
                    ['sparkles', 'Collection', 'Débloquez les cartes des personnalités et des monuments qui ont fait la Côte d\'Ivoire.'],
                    ['map', 'Passeport', 'Chaque région terminée ajoute un tampon. Combien en aurez-vous ?'],
                    ['trophy', 'Badges', 'Débloquez des réussites en jouant, en maintenant votre série et en relevant différents défis.'],
                ] as [$icon, $title, $text])
                    <div class="bg-white p-7">
                        <span class="inline-flex size-11 items-center justify-center rounded-xl {{ $loop->even ? 'bg-ci-50 text-ci-600' : 'bg-brand-50 text-brand-600' }}">
                            <x-admin.icon :name="$icon" class="size-6" />
                        </span>
                        <h3 class="mt-4 text-lg font-bold text-ink">{{ $title }}</h3>
                        <p class="mt-1.5 leading-relaxed text-stone-600">{{ $text }}</p>
                    </div>
                @endforeach
            </div>
        </div>
    </section>

    {{-- Téléchargement --}}
    <section id="telecharger" class="scroll-mt-20 px-4 sm:px-6">
        <div class="relative mx-auto grid max-w-6xl items-center overflow-hidden rounded-[2rem] bg-brand-500 px-6 pt-12 text-white sm:px-14 lg:grid-cols-[1fr_18rem] lg:gap-10 lg:pt-10">
            <div class="relative max-w-xl pb-12 lg:py-6">
                <h2 class="font-display text-3xl font-extrabold tracking-tight sm:text-4xl">Prêt à prendre la route ?</h2>
                <p class="mt-4 text-lg text-brand-50">Installez {{ config('app.name') }} sur votre téléphone Android et commencez par la première région.</p>
                <div class="mt-8">
                    @include('site.partials.play-button')
                </div>
            </div>
            <img src="{{ asset('images/effobi_reflechit.png') }}" alt="Effobi vous invite à jouer" class="mx-auto hidden max-h-72 w-auto self-end lg:block" loading="lazy">
        </div>
    </section>

    {{-- Questions fréquentes --}}
    <section id="faq" class="scroll-mt-20 pt-24">
        <div class="mx-auto max-w-3xl px-4 sm:px-6">
            <h2 class="font-display text-3xl font-extrabold tracking-tight text-ink sm:text-4xl">Questions fréquentes</h2>

            <div class="mt-8 divide-y divide-stone-200 border-y border-stone-200">
                @foreach ([
                    ['Faut-il créer un compte ?', "Oui. Un compte, créé avec votre e-mail ou votre compte Google, sauvegarde votre progression, vos récompenses et vos amis d'un appareil à l'autre."],
                    ['Comment fonctionnent les vies ?', 'Chaque partie utilise une vie. Les vies se rechargent automatiquement avec le temps : revenez un peu plus tard pour rejouer.'],
                    ["J'ai repéré une erreur dans une question.", "Merci ! Signalez-la directement depuis l'écran de la question dans l'application. Notre équipe vérifie chaque signalement."],
                    ['Mes données sont-elles vendues ?', "Non. Nous ne vendons ni ne louons vos données personnelles. Tout est détaillé dans notre <a href=\"".route('site.privacy')."\">politique de confidentialité</a>."],
                    ['Comment supprimer mon compte ?', "Depuis l'application, ou sans l'application depuis <a href=\"".route('site.account-deletion')."\">notre page de suppression de compte</a>. La suppression est immédiate et définitive."],
                ] as [$question, $answer])
                    <details class="group py-5">
                        <summary class="flex cursor-pointer list-none items-center justify-between gap-4 text-lg font-semibold text-ink [&::-webkit-details-marker]:hidden">
                            {{ $question }}
                            <span class="flex size-8 shrink-0 items-center justify-center rounded-full bg-white text-stone-500 ring-1 ring-stone-200 transition group-open:rotate-45" aria-hidden="true">
                                <x-admin.icon name="plus" class="size-4" />
                            </span>
                        </summary>
                        <p class="legal mt-3 pr-12">{!! $answer !!}</p>
                    </details>
                @endforeach
            </div>
        </div>
    </section>
@endsection
