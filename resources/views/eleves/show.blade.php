@extends('layouts.app')

@section('title', 'Détails Élève')

@section('content')
<style>
    /* Amélioration de l'affichage des numéros de téléphone sur mobile/tablette */
    .phone-link {
        display: inline-flex;
        align-items: center;
        padding: 4px 8px;
        border-radius: 4px;
        transition: all 0.3s ease;
    }
    
    .phone-link:hover {
        background-color: #f0f0f0;
        transform: scale(1.05);
    }
    
    .phone-number {
        font-weight: 600;
        letter-spacing: 0.5px;
    }
    
    /* Sur mobile et tablette */
    @media (max-width: 768px) {
        .phone-number {
            font-size: 18px !important;
            font-weight: 700 !important;
            color: #0d6efd !important;
            letter-spacing: 1px;
        }
        
        .phone-link {
            padding: 10px 16px;
            background-color: #e7f3ff;
            border-radius: 8px;
            display: inline-flex;
            align-items: center;
            min-height: 48px; /* Taille minimale pour faciliter le clic sur mobile */
            margin: 4px 0;
        }
        
        .phone-link i {
            font-size: 20px;
            color: #0d6efd;
            margin-right: 10px;
        }
        
        .phone-link:active {
            background-color: #b3d9ff;
            transform: scale(0.98);
        }
    }
    
    /* Sur très petits écrans */
    @media (max-width: 576px) {
        .phone-number {
            font-size: 20px !important;
            font-weight: 700 !important;
        }
        
        .phone-link {
            padding: 12px 18px;
            width: 100%;
            justify-content: center;
            min-height: 52px;
        }
        
        .phone-link i {
            font-size: 22px;
        }
    }
</style>
<div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2">
        <i class="fas fa-user-graduate me-2"></i>
        Détails de l'Élève
    </h1>
    <div class="btn-toolbar mb-2 mb-md-0">
        <a href="{{ route('eleves.index') }}" class="btn btn-outline-secondary">
            <i class="fas fa-arrow-left me-1"></i>
            Retour
        </a>
        <a href="{{ route('eleves.edit', $eleve->id) }}" class="btn btn-outline-primary ms-2">
            <i class="fas fa-edit me-1"></i>
            Modifier
        </a>
        <button type="button" class="btn btn-info ms-2 no-print" onclick="window.print()">
            <i class="fas fa-print me-1"></i>
            Imprimer (A4)
        </button>
    </div>
</div>

@if(session('success'))
<div class="alert alert-success alert-dismissible fade show" role="alert">
    {{ session('success') }}
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
@endif

@if(session('error'))
<div class="alert alert-danger alert-dismissible fade show" role="alert">
    {{ session('error') }}
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
@endif

@php
    $parent = $eleve->parents->first();
    $parentUser = $parent && isset($parent->utilisateur) ? $parent->utilisateur : null;
    $schoolInfo = \App\Helpers\SchoolHelper::getSchoolInfo();
@endphp

<!-- Fiche d'impression compacte (une seule page A4) -->
<div class="fiche-impression d-none d-print-block">
    <div style="width:100%;">
        <!-- En-tête avec logo et nom de l'école -->
        <div style="text-align:center; margin-bottom:16px; border-bottom:2px solid #333; padding-bottom:8px;">
            <div style="display:flex; align-items:center; justify-content:center; gap:12px; margin-bottom:8px;">
                @if($schoolInfo['logo_url'])
                    <img src="{{ $schoolInfo['logo_url'] }}" alt="Logo" style="height:50px; max-width:120px; object-fit:contain;">
                @endif
                <div>
                    <h2 style="margin:0; font-size:20px; font-weight:bold;">{{ $schoolInfo['school_name'] }}</h2>
                    @if($schoolInfo['school_slogan'])
                        <p style="margin:2px 0 0 0; font-size:12px; color:#666; font-style:italic;">{{ $schoolInfo['school_slogan'] }}</p>
                    @endif
                </div>
            </div>
            <h3 style="margin:0; font-size:16px; color:#333;">Fiche Élève</h3>
        </div>
        <div style="display:flex; gap:16px; align-items:flex-start;">
            <div style="flex:0 0 120px; text-align:center;">
                <div style="width:110px; height:110px; border:1px solid #ccc; border-radius:6px; overflow:hidden; display:inline-block;">
                    @if($eleve->utilisateur && $eleve->utilisateur->photo_profil)
                        <img src="{{ asset('storage/' . $eleve->utilisateur->photo_profil) }}" alt="Photo" style="width:110px; height:110px; object-fit:cover;">
                    @else
                        <img src="{{ asset('images/default-avatar.png') }}" alt="Photo" style="width:110px; height:110px; object-fit:cover;">
                    @endif
                </div>
            </div>
            <div style="flex:1 1 auto;">
                <div style="display:grid; grid-template-columns:220px 1fr; column-gap:8px; row-gap:6px; font-size:14px;">
                    <div><strong>Classe:</strong></div><div>{{ $eleve->classe->nom ?? 'N/A' }}</div>
                    <div><strong>Matricule:</strong></div><div>{{ $eleve->numero_etudiant ?? 'N/A' }}</div>
                    <div><strong>Nom:</strong></div><div>{{ $eleve->utilisateur->nom ?? 'N/A' }}</div>
                    <div><strong>Prénom:</strong></div><div>{{ $eleve->utilisateur->prenom ?? 'N/A' }}</div>
                    <div><strong>Gmail:</strong></div><div>{{ $eleve->utilisateur->email ?? 'N/A' }}</div>
                    <div><strong>Téléphone:</strong></div>
                    <div>
                        @if($eleve->utilisateur->telephone)
                            <a href="tel:{{ $eleve->utilisateur->telephone }}" class="phone-link text-decoration-none">
                                <i class="fas fa-phone me-1"></i>
                                <span class="phone-number">{{ $eleve->utilisateur->telephone }}</span>
                            </a>
                        @else
                            <span class="text-muted">N/A</span>
                        @endif
                    </div>
                    <div><strong>Adresse:</strong></div><div>{{ $eleve->utilisateur->adresse ?? 'N/A' }}</div>
                    <div><strong>Lieu de naissance:</strong></div><div>{{ $eleve->utilisateur->lieu_naissance ?? 'N/A' }}</div>
                    <div><strong>Sexe:</strong></div><div>{{ ($eleve->utilisateur->sexe ?? '') === 'M' ? 'Masculin' : (($eleve->utilisateur->sexe ?? '') === 'F' ? 'Féminin' : 'N/A') }}</div>
                    <div><strong>Nom et prénom du parent:</strong></div><div>
                        @if($parentUser)
                            {{ ($parentUser->nom ?? '') . ' ' . ($parentUser->prenom ?? '') }}
                        @else
                            N/A
                        @endif
                    </div>
                    <div><strong>Gmail du parent:</strong></div><div>{{ $parentUser->email ?? 'N/A' }}</div>
                    <div><strong>Numéro du parent:</strong></div>
                    <div>
                        @if($parentUser && $parentUser->telephone)
                            <a href="tel:{{ $parentUser->telephone }}" class="phone-link text-decoration-none">
                                <i class="fas fa-phone me-1"></i>
                                <span class="phone-number">{{ $parentUser->telephone }}</span>
                            </a>
                        @else
                            <span class="text-muted">N/A</span>
                        @endif
                    </div>
                    <div><strong>Mot de passe élève:</strong></div><div>student123</div>
                    <div><strong>Mot de passe parent:</strong></div><div>parent123</div>
                </div>
            </div>
        </div>
    </div>
    <!-- Pied de page avec adresse et téléphone -->
    <div style="margin-top:16px; padding-top:8px; border-top:1px solid #ccc; text-align:center; font-size:12px; color:#666;">
        <div style="margin-bottom:4px;"><strong>{{ $schoolInfo['school_name'] }}</strong></div>
        <div style="margin-bottom:2px;">{{ $schoolInfo['school_address'] }}</div>
        @if($schoolInfo['school_phone'])
            <div>Téléphone: {{ $schoolInfo['school_phone'] }}</div>
        @endif
        @if($schoolInfo['school_email'])
            <div>Email: {{ $schoolInfo['school_email'] }}</div>
        @endif
    </div>
</div>

<!-- Mot de passe par défaut pour impression et rappel -->
<div class="alert alert-info py-2 px-3 mb-3">
    <i class="fas fa-key me-2"></i>
    Mot de passe par défaut de l'élève: <strong>student123</strong>
    <span class="text-muted">(à modifier après première connexion)</span>
    <span class="d-inline d-print-inline ms-2"><i class="fas fa-info-circle me-1"></i>Cette information sera imprimée.</span>
    <span class="d-inline d-print-none ms-2">Cette information sera incluse lors de l'impression.</span>
    
</div>

<!-- Informations personnelles et scolaires côte à côte -->
<div class="row g-3 mb-4 align-items-stretch">
    <!-- Informations personnelles -->
    <div class="col-12 col-md-6">
        <div class="card h-100">
            <div class="card-header bg-primary text-white">
                <h5 class="mb-0">Informations Personnelles</h5>
            </div>
            <div class="card-body">
                <div class="row mb-3">
                    <div class="col-md-12 text-center mb-4">
                        <div class="mb-3">
                            <x-profile-image 
                                :photo-path="$eleve->utilisateur->photo_profil ?? null"
                                :name="($eleve->utilisateur->prenom ?? '') . ' ' . ($eleve->utilisateur->nom ?? '')"
                                size="lg" 
                                class="img-thumbnail" />
                            
                            <div class="mt-2">
                                <button type="button" class="btn btn-sm btn-outline-primary me-2" data-bs-toggle="modal" data-bs-target="#uploadPhotoModal">
                                    <i class="fas fa-camera me-1"></i> Changer la photo
                                </button>
                                @if($eleve->utilisateur->photo_profil)
                                    <form action="{{ route('eleves.delete-photo', $eleve->id) }}" method="POST" class="d-inline">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="btn btn-sm btn-danger" onclick="return confirm('Êtes-vous sûr de vouloir supprimer cette photo de profil ?')">
                                            <i class="fas fa-trash-alt me-1"></i> Supprimer
                                        </button>
                                    </form>
                                @endif
                            </div>
                        <h4 class="mt-3">
                            @if($eleve->utilisateur)
                                @if($eleve->utilisateur->nom && $eleve->utilisateur->prenom)
                                    {{ strtoupper($eleve->utilisateur->nom) }} {{ ucfirst($eleve->utilisateur->prenom) }}
                                @elseif($eleve->utilisateur->name)
                                    {{ $eleve->utilisateur->name }}
                                @else
                                    Nom non disponible
                                @endif
                            @else
                                Utilisateur manquant
                            @endif
                        </h4>
                        <p class="text-muted">
                            <span class="badge bg-{{ $eleve->actif ? 'success' : 'danger' }}">
                                {{ $eleve->actif ? 'Actif' : 'Inactif' }}
                            </span>
                            <span class="badge bg-info ms-2">{{ ucfirst($eleve->statut) }}</span>
                        </p>
                        </div>
                    </div>
                </div>
                
                <div class="row mb-2">
                    <div class="col-md-4 fw-bold">Matricule:</div>
                    <div class="col-md-8">{{ $eleve->numero_etudiant }}</div>
                </div>
                
                <div class="row mb-2">
                    <div class="col-md-4 fw-bold">Email:</div>
                    <div class="col-md-8">{{ $eleve->utilisateur->email ?? 'Non défini' }}</div>
                </div>
                
                <div class="row mb-2">
                    <div class="col-md-4 fw-bold">Téléphone:</div>
                    <div class="col-md-8">
                        @if($eleve->utilisateur->telephone)
                            <a href="tel:{{ $eleve->utilisateur->telephone }}" class="phone-link text-decoration-none">
                                <i class="fas fa-phone me-1"></i>
                                <span class="phone-number">{{ $eleve->utilisateur->telephone }}</span>
                            </a>
                        @else
                            <span class="text-muted">Non défini</span>
                        @endif
                    </div>
                </div>
                
                <div class="row mb-2">
                    <div class="col-md-4 fw-bold">Adresse:</div>
                    <div class="col-md-8">{{ $eleve->utilisateur->adresse }}</div>
                </div>
                
                <div class="row mb-2">
                    <div class="col-md-4 fw-bold">Date de naissance:</div>
                    <div class="col-md-8">{{ $eleve->utilisateur->date_naissance }}</div>
                </div>
                
                <div class="row mb-2">
                    <div class="col-md-4 fw-bold">Lieu de naissance:</div>
                    <div class="col-md-8">{{ $eleve->utilisateur->lieu_naissance }}</div>
                </div>
                
                <div class="row mb-2">
                    <div class="col-md-4 fw-bold">Sexe:</div>
                    <div class="col-md-8">{{ $eleve->utilisateur->sexe == 'M' ? 'Masculin' : 'Féminin' }}</div>
                </div>
                
                <div class="row mb-2">
                    <div class="col-md-4 fw-bold">Date d'inscription:</div>
                    <div class="col-md-8">{{ $eleve->date_inscription }}</div>
                </div>
            </div>
        </div>
    </div>
    
    <!-- Informations scolaires -->
    <div class="col-12 col-md-6">
        <div class="card h-100">
            <div class="card-header bg-info text-white">
                <h5 class="mb-0">Informations Scolaires</h5>
            </div>
            <div class="card-body">
                <div class="row mb-2">
                    <div class="col-md-4 fw-bold">Classe:</div>
                    <div class="col-md-8">
                        @if($eleve->classe)
                            <a href="{{ route('classes.show', $eleve->classe->id) }}" class="text-decoration-none">
                                {{ $eleve->classe->nom }}
                            </a>
                        @else
                            Non assigné
                        @endif
                    </div>
                </div>
                
                <div class="row mb-2">
                    <div class="col-md-4 fw-bold">Statut:</div>
                    <div class="col-md-8">
                        <span class="badge bg-{{ $eleve->statut == 'actif' ? 'success' : ($eleve->statut == 'suspendu' ? 'warning' : 'secondary') }}">
                            {{ ucfirst($eleve->statut) }}
                        </span>
                    </div>
                </div>
                
                <!-- Statistiques -->
                <div class="mt-4">
                    <h6 class="border-bottom pb-2">Statistiques</h6>
                    <div class="row">
                        <div class="col-6 mb-3">
                            <div class="card bg-light">
                                <div class="card-body py-2 text-center">
                                    <h3 class="mb-0">{{ $eleve->notes->count() }}</h3>
                                    <small class="text-muted">Notes</small>
                                </div>
                            </div>
                        </div>
                        <div class="col-6 mb-3">
                            <div class="card bg-light">
                                <div class="card-body py-2 text-center">
                                    <h3 class="mb-0">{{ $eleve->absences->count() }}</h3>
                                    <small class="text-muted">Absences</small>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                
                </div>
            </div>
        </div>
    </div>
</div>
<!-- Fin de la section Informations Personnelles et Scolaires côte à côte -->

<!-- Parents / Tuteurs - En dessous des informations personnelles et scolaires -->
<div class="card mb-4">
    <div class="card-header bg-success text-white d-flex justify-content-between align-items-center">
        <h5 class="mb-0">Parents / Tuteurs</h5>
        <button type="button" class="btn btn-sm btn-light" data-bs-toggle="modal" data-bs-target="#addParentModal">
            <i class="fas fa-plus me-1"></i>
            Ajouter un parent
        </button>
    </div>
    <div class="card-body">
        @if($eleve->parents->count() > 0)
        <div class="table-responsive">
            <table class="table table-striped table-hover">
                <thead class="table-light">
                    <tr>
                        <th>Nom</th>
                        <th>Lien de parenté</th>
                        <th>Contact</th>
                        <th>Responsable légal</th>
                        <th>Contact d'urgence</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($eleve->parents as $parent)
                    <tr>
                        <td>
                            @if($parent->utilisateur)
                                <strong class="text-primary">
                                    @if($parent->utilisateur->nom && $parent->utilisateur->prenom)
                                        {{ strtoupper($parent->utilisateur->nom) }} {{ ucfirst($parent->utilisateur->prenom) }}
                                    @elseif($parent->utilisateur->name)
                                        {{ $parent->utilisateur->name }}
                                    @else
                                        Parent sans nom (ID: {{ $parent->utilisateur->id }})
                                    @endif
                                </strong>
                            @else
                                <span class="text-danger">Parent sans utilisateur</span>
                            @endif
                        </td>
                        <td>
                            <span class="badge bg-secondary">
                                {{ ucfirst($parent->pivot->lien_parente ?? 'Non défini') }}
                            </span>
                        </td>
                        <td>
                            @if($parent->utilisateur)
                                <small class="d-block">
                                    <i class="fas fa-envelope me-1"></i>
                                    {{ $parent->utilisateur->email ?? 'Email non défini' }}
                                </small>
                                <small class="d-block">
                                    @if($parent->utilisateur->telephone)
                                        <a href="tel:{{ $parent->utilisateur->telephone }}" class="phone-link text-decoration-none">
                                            <i class="fas fa-phone me-1"></i>
                                            <span class="phone-number">{{ $parent->utilisateur->telephone }}</span>
                                        </a>
                                    @else
                                        <span class="text-muted">Téléphone non défini</span>
                                    @endif
                                </small>
                            @else
                                <span class="text-muted">Contact non disponible</span>
                            @endif
                        </td>
                        <td>
                            @if(isset($parent->pivot->responsable_legal) && $parent->pivot->responsable_legal)
                                <span class="badge bg-success">
                                    <i class="fas fa-check me-1"></i>Oui
                                </span>
                            @else
                                <span class="badge bg-secondary">Non</span>
                            @endif
                        </td>
                        <td>
                            @if(isset($parent->pivot->contact_urgence) && $parent->pivot->contact_urgence)
                                <span class="badge bg-warning text-dark">
                                    <i class="fas fa-exclamation-triangle me-1"></i>Oui
                                </span>
                            @else
                                <span class="badge bg-secondary">Non</span>
                            @endif
                        </td>
                        <td>
                            <div class="btn-group btn-group-sm">
                                <a href="#" class="btn btn-outline-primary" title="Voir détails">
                                    <i class="fas fa-eye"></i>
                                </a>
                                <button type="button" class="btn btn-outline-danger" title="Dissocier">
                                    <i class="fas fa-unlink"></i>
                                </button>
                            </div>
                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @else
        <div class="text-center py-4">
            <p class="text-muted mb-0">
                <i class="fas fa-info-circle me-1"></i>
                Aucun parent ou tuteur associé à cet élève.
            </p>
        </div>
        @endif
    </div>
</div>
<!-- Fin de la section Parents / Tuteurs -->

<!-- Factures de l'élève -->
<div class="card mb-4">
	<div class="card-header bg-warning text-dark d-flex justify-content-between align-items-center">
		<h5 class="mb-0">Paiements et Frais de Scolarité</h5>
		@if(auth()->user()?->hasPermission('paiements.view'))
			<a href="{{ route('factures.index') }}" class="btn btn-sm btn-light">
				<i class="fas fa-file-invoice me-1"></i> Aller aux factures
			</a>
		@endif
	</div>
	<div class="card-body">
		@if(($facturesEleve ?? collect())->count() > 0)
			<div class="table-responsive">
				<table class="table table-striped align-middle">
					<thead class="table-light">
						<tr>
							<th>N° facture</th>
							<th>Date</th>
							<th class="text-end">Montant</th>
							<th>Statut</th>
							<th class="text-end">Action</th>
						</tr>
					</thead>
					<tbody>
					@foreach($facturesEleve as $facture)
						<tr>
							<td><span class="fw-semibold">{{ $facture->numero_facture }}</span></td>
							<td>{{ optional($facture->date_facture)->format('d/m/Y') ?: '—' }}</td>
							<td class="text-end fw-semibold">{{ number_format($facture->total, 0, ',', ' ') }} GNF</td>
							<td>
								<span class="badge bg-{{ $facture->statutBadgeClass() }}">
									{{ $facture->statutLibelle() }}
								</span>
							</td>
							<td class="text-end">
								@if(auth()->user()?->hasPermission('paiements.view'))
									<a href="{{ route('factures.pdf', $facture) }}"
									   class="btn btn-sm btn-outline-primary" target="_blank">
										<i class="fas fa-eye me-1"></i> Voir
									</a>
								@endif
							</td>
						</tr>
					@endforeach
					</tbody>
				</table>
			</div>
		@else
			<p class="text-muted mb-0">
				<i class="fas fa-info-circle me-1"></i>
				Aucune facture pour cet élève.
			</p>
		@endif
	</div>
</div>

<!-- Actions sur l'élève -->
<div class="card mb-4 no-print">
    <div class="card-header bg-dark text-white">
        <h5 class="mb-0"><i class="fas fa-bolt me-2"></i>Actions</h5>
    </div>
    <div class="card-body">
        <div class="d-flex flex-wrap gap-2">
            <a href="{{ route('eleves.edit', $eleve->id) }}" class="btn btn-warning">
                <i class="fas fa-edit me-1"></i> Modifier
            </a>

            @if($eleve->actif)
                <form method="POST" action="{{ route('eleves.deactivate', $eleve) }}" class="d-inline"
                      onsubmit="return confirm('Êtes-vous sûr de vouloir désactiver l\'élève {{ $eleve->utilisateur->prenom }} {{ $eleve->utilisateur->nom }} ?\n\nCette action rendra l\'élève inactif et il ne pourra plus accéder à son compte.')">
                    @csrf
                    @method('PATCH')
                    <button type="submit" class="btn btn-danger">
                        <i class="fas fa-pause me-1"></i> Désactiver
                    </button>
                </form>
            @else
                <form method="POST" action="{{ route('eleves.reactivate', $eleve) }}" class="d-inline">
                    @csrf
                    @method('PATCH')
                    <button type="submit" class="btn btn-success">
                        <i class="fas fa-play me-1"></i> Réactiver
                    </button>
                </form>
            @endif

            @if($eleve->exempte_frais)
                <button type="button" class="btn btn-secondary" disabled title="Élève exempté des frais de scolarité">
                    <i class="fas fa-gift me-1"></i> Exempté des frais
                </button>
            @elseif($eleve->fraisScolarite->where('type_frais', 'scolarite')->count() > 0)
                <button type="button" class="btn btn-outline-success" disabled title="Frais de scolarité déjà créés">
                    <i class="fas fa-check-circle me-1"></i> Frais créés
                </button>
            @else
                <a href="{{ route('paiements.create') }}?eleve_id={{ $eleve->id }}" class="btn btn-success">
                    <i class="fas fa-credit-card me-1"></i> Créer frais de scolarité
                </a>
            @endif

            @php
                $carteActive = $eleve->cartesScolaires->where('statut', 'active')->first();
            @endphp
            @if($carteActive)
                <button type="button" class="btn btn-outline-info" disabled title="Carte scolaire active ({{ $carteActive->numero_carte }})">
                    <i class="fas fa-id-card me-1"></i> Carte active
                </button>
            @else
                <a href="{{ route('cartes-scolaires.create') }}?eleve_id={{ $eleve->id }}" class="btn btn-primary">
                    <i class="fas fa-id-card me-1"></i> Créer carte scolaire
                </a>
            @endif

            <a href="{{ route('absences.eleve', $eleve->id) }}" class="btn btn-outline-warning">
                <i class="fas fa-calendar-times me-1"></i> Voir absences
            </a>
            <a href="{{ route('notes.eleve', $eleve->id) }}" class="btn btn-outline-info">
                <i class="fas fa-graduation-cap me-1"></i> Voir notes
            </a>
            <a href="{{ route('factures.create') }}?eleve_id={{ $eleve->id }}" class="btn btn-outline-primary">
                <i class="fas fa-file-invoice me-1"></i> Facturation
            </a>

            <form method="POST" action="{{ route('eleves.delete-permanent', $eleve) }}" class="d-inline"
                  onsubmit="return confirm('Êtes-vous sûr de vouloir supprimer définitivement l\'élève {{ $eleve->utilisateur->prenom }} {{ $eleve->utilisateur->nom }} ?\n\nCette action supprimera :\n- L\'élève et son compte utilisateur\n- Tous ses frais de scolarité\n- Toutes ses notes\n- Toutes ses absences\n- Ses cartes scolaires\n- Sa photo de profil\n- Toutes les relations avec les parents\n\nCette action est irréversible !')">
                @csrf
                @method('DELETE')
                <button type="submit" class="btn btn-outline-danger">
                    <i class="fas fa-trash-alt me-1"></i> Supprimer définitivement
                </button>
            </form>
        </div>
    </div>
</div>

@push('styles')
<style>
@media print {
    @page { size: A4 portrait; margin: 12mm; }
    .no-print, .top-navbar, .sidebar, .btn, .btn-toolbar, .navbar, .sidebar-overlay { display: none !important; }
    .main-content { margin: 0 !important; padding: 0 !important; }
    .container-fluid { padding: 0 !important; }
    .main-content .container-fluid > *:not(.fiche-impression) { display: none !important; }
    .fiche-impression { display: block !important; }
    .card, .card-header { box-shadow: none !important; border: none !important; background: transparent !important; }
}
.table td, .table th { vertical-align: middle; }
.photo-dropzone {
    border: 2px dashed #0d6efd;
    border-radius: 10px;
    background: #f8fbff;
    cursor: pointer;
}
.photo-dropzone:hover { background: #eef6ff; }
</style>
@endpush
@endsection

@push('modals')
<div class="modal fade" id="uploadPhotoModal" tabindex="-1" aria-labelledby="uploadPhotoModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form id="uploadPhotoForm" action="{{ route('eleves.upload-photo', $eleve) }}" method="POST" enctype="multipart/form-data">
                @csrf
                <div class="modal-header">
                    <h5 class="modal-title" id="uploadPhotoModalLabel">
                        <i class="fas fa-camera me-2"></i>
                        Ajouter une photo de profil
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
                </div>
                <div class="modal-body">
                    <label for="photo_profil" class="photo-dropzone d-block text-center p-4 mb-2">
                        <i class="fas fa-image fa-2x mb-2 d-block text-primary"></i>
                        <span class="fw-semibold">Cliquer pour choisir une photo</span>
                        <span id="photo_profil_name" class="d-block small text-muted mt-1">Aucun fichier sélectionné</span>
                    </label>
                    <input type="file" class="d-none" id="photo_profil" name="photo_profil" accept="image/*" required>
                    <div class="form-text text-center">Formats acceptés : JPG, PNG, GIF, WEBP. Une photo de plus de 2 Mo est compressée automatiquement, puis enregistrée en portrait.</div>
                    @error('photo_profil')
                        <div class="invalid-feedback d-block text-center">{{ $message }}</div>
                    @enderror
                    <div id="preview" class="text-center mt-3" style="display: none;">
                        <img id="preview-image" src="" alt="Prévisualisation" class="img-thumbnail" style="width: 96px; height: 128px; object-fit: cover;">
                        <span id="photo_profil_status" class="d-block small text-muted mt-2"></span>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annuler</button>
                    <button type="submit" class="btn btn-primary">
                        <i class="fas fa-upload me-1"></i>
                        Télécharger
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
@endpush

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const input = document.getElementById('photo_profil');
    const nameEl = document.getElementById('photo_profil_name');
    const preview = document.getElementById('preview');
    const previewImage = document.getElementById('preview-image');
    const statusEl = document.getElementById('photo_profil_status');
    const form = document.getElementById('uploadPhotoForm');
    const submitBtn = form ? form.querySelector('button[type="submit"]') : null;
    let preparing = false;

    function formatSize(bytes) {
        if (bytes >= 1024 * 1024) {
            return (bytes / (1024 * 1024)).toFixed(1).replace('.', ',') + ' Mo';
        }
        return Math.max(1, Math.round(bytes / 1024)) + ' Ko';
    }

    function canvasToJpeg(canvas, quality) {
        return new Promise(function (resolve) {
            canvas.toBlob(function (blob) { resolve(blob); }, 'image/jpeg', quality);
        });
    }

    async function toPortraitFile(file) {
        const bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
        const width = bitmap.width;
        const height = bitmap.height;
        const targetRatio = 3 / 4;
        let cropX = 0;
        let cropY = 0;
        let cropW = width;
        let cropH = height;

        if (width / height > targetRatio) {
            cropW = Math.round(height * targetRatio);
            cropX = Math.round((width - cropW) / 2);
        }

        const maxHeight = 1200;
        const scale = cropH > maxHeight ? maxHeight / cropH : 1;
        const canvas = document.createElement('canvas');
        canvas.width = Math.max(1, Math.round(cropW * scale));
        canvas.height = Math.max(1, Math.round(cropH * scale));
        canvas.getContext('2d').drawImage(bitmap, cropX, cropY, cropW, cropH, 0, 0, canvas.width, canvas.height);
        if (bitmap.close) bitmap.close();

        let quality = 0.85;
        let blob = await canvasToJpeg(canvas, quality);
        while (blob && blob.size > 2 * 1024 * 1024 && quality > 0.45) {
            quality = Math.round((quality - 0.08) * 100) / 100;
            blob = await canvasToJpeg(canvas, quality);
        }
        if (!blob) {
            throw new Error('compression');
        }

        const baseName = file.name.replace(/\.[^.]+$/, '') || 'photo';
        return new File([blob], baseName + '.jpg', { type: 'image/jpeg', lastModified: Date.now() });
    }

    input?.addEventListener('change', async function () {
        const file = this.files && this.files[0];
        if (!file) {
            if (nameEl) nameEl.textContent = 'Aucun fichier sélectionné';
            if (preview) preview.style.display = 'none';
            if (statusEl) statusEl.textContent = '';
            return;
        }
        if (!file.type.startsWith('image/')) {
            this.value = '';
            alert('Veuillez sélectionner une image.');
            return;
        }

        preparing = true;
        if (submitBtn) submitBtn.disabled = true;
        if (nameEl) nameEl.textContent = file.name;
        if (statusEl) statusEl.textContent = 'Préparation de la photo…';
        if (preview) preview.style.display = 'block';

        try {
            const prepared = await toPortraitFile(file);
            const transfer = new DataTransfer();
            transfer.items.add(prepared);
            input.files = transfer.files;
            if (previewImage) previewImage.src = URL.createObjectURL(prepared);
            if (nameEl) nameEl.textContent = prepared.name;
            if (statusEl) {
                const reduced = prepared.size < file.size;
                statusEl.textContent = reduced
                    ? 'Photo adaptée en portrait (' + formatSize(file.size) + ' → ' + formatSize(prepared.size) + ').'
                    : 'Photo en portrait (' + formatSize(prepared.size) + ').';
            }
        } catch (error) {
            const reader = new FileReader();
            reader.onload = function (e) {
                if (previewImage) previewImage.src = e.target.result;
            };
            reader.readAsDataURL(file);
            if (statusEl) statusEl.textContent = 'La photo sera compressée et mise en portrait à l’enregistrement.';
        } finally {
            preparing = false;
            if (submitBtn) submitBtn.disabled = false;
        }
    });

    form?.addEventListener('submit', function (e) {
        if (preparing) {
            e.preventDefault();
            return;
        }
        if (!input || !input.files || !input.files[0]) {
            e.preventDefault();
            alert('Veuillez d’abord choisir une photo.');
        }
    });

    @if($errors->has('photo_profil'))
    const modalEl = document.getElementById('uploadPhotoModal');
    if (modalEl && window.bootstrap) {
        new bootstrap.Modal(modalEl).show();
    }
    @endif
});
</script>
@endpush