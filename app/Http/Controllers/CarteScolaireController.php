<?php

namespace App\Http\Controllers;

use App\Models\AnneeScolaire;
use App\Models\CarteScolaire;
use App\Models\Eleve;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

class CarteScolaireController extends Controller
{
    /**
     * Vérification publique d'une carte scolaire (scan QR).
     */
    public function verifier(string $numero)
    {
        $carte = CarteScolaire::with(['eleve.utilisateur', 'eleve.classe'])
            ->where('numero_carte', $numero)
            ->first();

        return view('cartes-scolaires.verifier', compact('carte'));
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $query = CarteScolaire::with(['eleve.utilisateur', 'eleve.classe', 'emisePar', 'valideePar']);

        // Filtres
        if ($request->filled('statut')) {
            $query->where('statut', $request->statut);
        }

        if ($request->filled('type_carte')) {
            $query->where('type_carte', $request->type_carte);
        }

        if ($request->filled('eleve_id')) {
            $query->where('eleve_id', $request->eleve_id);
        }

        if ($request->filled('classe_id')) {
            $query->whereHas('eleve', function ($q) use ($request) {
                $q->where('classe_id', $request->classe_id);
            });
        }

        if ($request->filled('numero_carte')) {
            $query->where('numero_carte', 'like', '%' . $request->numero_carte . '%');
        }

        $cartes = $query->orderBy('created_at', 'desc')->paginate(20);

        $eleves = $this->elevesAnneeActive();
        $classes = \App\Models\Classe::actif()->orderBy('nom')->get();

        return view('cartes-scolaires.index', compact('cartes', 'eleves', 'classes'));
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(Request $request)
    {
        $eleves = $this->elevesAnneeActive();

        // Si un eleve_id est passé, pré-sélectionner cet élève
        $selectedEleveId = $request->get('eleve_id');

        return view('cartes-scolaires.create', compact('eleves', 'selectedEleveId'));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $request->validate([
            'eleve_id' => 'required|exists:eleves,id',
            'type_carte' => 'required|in:standard,temporaire,remplacement',
            'date_emission' => 'required|date',
            'date_expiration' => 'required|date|after:date_emission',
            'observations' => 'nullable|string|max:500'
        ]);

        try {
            DB::transaction(function() use ($request) {
                $eleve = Eleve::with(['utilisateur', 'classe'])->findOrFail($request->eleve_id);
                
                // Générer le numéro de carte
                $numeroCarte = CarteScolaire::genererNumeroCarte();
                $qrCode = $this->genererQrCodeCarte($numeroCarte);

                // Créer la carte scolaire
                $carte = CarteScolaire::create([
                    'eleve_id' => $request->eleve_id,
                    'numero_carte' => $numeroCarte,
                    'date_emission' => $request->date_emission,
                    'date_expiration' => $request->date_expiration,
                    'statut' => 'active',
                    'type_carte' => $request->type_carte,
                    'photo_path' => $eleve->utilisateur->photo_profil ?? null,
                    'qr_code' => $qrCode,
                    'observations' => $request->observations,
                    'emise_par' => auth()->id()
                ]);

                // Si c'est une carte standard, désactiver les autres cartes de l'élève
                if ($request->type_carte === 'standard') {
                    CarteScolaire::where('eleve_id', $request->eleve_id)
                        ->where('id', '!=', $carte->id)
                        ->where('statut', 'active')
                        ->update(['statut' => 'annulee']);
                }
            });

            return redirect()->route('cartes-scolaires.index')
                ->with('success', 'Carte scolaire créée avec succès.');

        } catch (\Exception $e) {
            return redirect()->back()
                ->withInput()
                ->with('error', 'Erreur lors de la création de la carte : ' . $e->getMessage());
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(CarteScolaire $cartes_scolaire)
    {
        $cartes_scolaire->load(['eleve.utilisateur', 'eleve.classe', 'emisePar', 'valideePar']);
        
        return view('cartes-scolaires.show', compact('cartes_scolaire'));
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(CarteScolaire $cartes_scolaire)
    {
        $cartes_scolaire->load(['eleve.utilisateur']);
        
        return view('cartes-scolaires.edit', compact('cartes_scolaire'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, CarteScolaire $cartes_scolaire)
    {
        $rules = [
            'statut' => 'required|in:active,expiree,suspendue,annulee',
            'date_expiration' => 'required|date',
            'observations' => 'nullable|string|max:500',
        ];

        if ($cartes_scolaire->date_emission) {
            $rules['date_expiration'] .= '|after:' . $cartes_scolaire->date_emission->format('Y-m-d');
        }

        $request->validate($rules);

        try {
            $cartes_scolaire->update([
                'statut' => $request->statut,
                'date_expiration' => $request->date_expiration,
                'observations' => $request->observations,
                'validee_par' => auth()->id()
            ]);

            return redirect()->route('cartes-scolaires.show', $cartes_scolaire)
                ->with('success', 'Carte scolaire mise à jour avec succès.');

        } catch (\Exception $e) {
            return redirect()->back()
                ->withInput()
                ->with('error', 'Erreur lors de la mise à jour : ' . $e->getMessage());
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(CarteScolaire $cartes_scolaire)
    {
        try {
            $cartes_scolaire->delete();
            
            return redirect()->route('cartes-scolaires.index')
                ->with('success', 'Carte scolaire supprimée avec succès.');

        } catch (\Exception $e) {
            return redirect()->back()
                ->with('error', 'Erreur lors de la suppression : ' . $e->getMessage());
        }
    }

    /**
     * Imprimer une carte scolaire
     */
    public function imprimer(CarteScolaire $cartes_scolaire)
    {
        $cartes_scolaire->load(['eleve.utilisateur', 'eleve.classe', 'emisePar']);
        
        return view('cartes-scolaires.imprimer', compact('cartes_scolaire'));
    }

    /**
     * Crée une carte standard pour chaque élève coché qui n'en a pas encore.
     */
    public function creerPlusieurs(Request $request)
    {
        $request->validate([
            'eleve_ids' => 'required|array|min:1|max:200',
            'eleve_ids.*' => 'integer|exists:eleves,id',
        ], [
            'eleve_ids.required' => 'Cochez au moins un élève.',
            'eleve_ids.min' => 'Cochez au moins un élève.',
        ]);

        $ids = array_values(array_unique(array_map('intval', $request->input('eleve_ids'))));
        $dateExpiration = $this->dateExpirationCarteStandard();
        $creees = [];
        $dejaActives = 0;

        try {
            DB::transaction(function () use ($ids, $dateExpiration, &$creees, &$dejaActives) {
                $eleves = Eleve::with('utilisateur')->whereIn('id', $ids)->get();

                foreach ($eleves as $eleve) {
                    $aDejaUneCarte = CarteScolaire::where('eleve_id', $eleve->id)
                        ->where('statut', 'active')
                        ->exists();

                    if ($aDejaUneCarte || !$eleve->utilisateur) {
                        $dejaActives++;
                        continue;
                    }

                    $creees[] = $this->creerCarteStandard($eleve, $dateExpiration)->id;
                }
            });
        } catch (\Exception $e) {
            return redirect()->back()->with('error', 'Erreur lors de la création des cartes : ' . $e->getMessage());
        }

        $count = count($creees);
        if ($count === 0) {
            return redirect()->back()->with('error', 'Aucune carte créée. Les élèves cochés ont déjà une carte active.');
        }

        $message = $count . ' carte' . ($count > 1 ? 's' : '') . ' scolaire' . ($count > 1 ? 's' : '') . ' créée' . ($count > 1 ? 's' : '') . '.';
        if ($dejaActives > 0) {
            $message .= ' ' . $dejaActives . ' élève' . ($dejaActives > 1 ? 's avaient' : ' avait') . ' déjà une carte active.';
        }

        return redirect()->route('cartes-scolaires.index', ['statut' => 'active'])
            ->with('success', $message)
            ->with('nouvelles_cartes', $creees);
    }

    private function dateExpirationCarteStandard(): string
    {
        $expiration = now()->month > 6
            ? now()->addYear()->month(6)->day(30)
            : now()->month(6)->day(30);

        if ($expiration->isPast()) {
            $expiration = $expiration->addYear();
        }

        return $expiration->toDateString();
    }

    private function creerCarteStandard(Eleve $eleve, string $dateExpiration): CarteScolaire
    {
        $numeroCarte = CarteScolaire::genererNumeroCarte();

        return CarteScolaire::create([
            'eleve_id' => $eleve->id,
            'numero_carte' => $numeroCarte,
            'date_emission' => now()->toDateString(),
            'date_expiration' => $dateExpiration,
            'statut' => 'active',
            'type_carte' => 'standard',
            'photo_path' => $eleve->utilisateur->photo_profil ?? null,
            'qr_code' => $this->genererQrCodeCarte($numeroCarte),
            'observations' => null,
            'emise_par' => auth()->id(),
        ]);
    }

    /**
     * Imprimer plusieurs cartes scolaires (8 par page A4)
     */
    public function imprimerPlusieurs(Request $request)
    {
        // Récupérer les IDs depuis les paramètres GET ou POST
        $carteIds = $request->input('cartes', []);
        
        // Si c'est une chaîne séparée par des virgules, la convertir en tableau
        if (is_string($carteIds)) {
            $carteIds = explode(',', $carteIds);
            $carteIds = array_filter($carteIds, function($id) {
                return !empty(trim($id));
            });
        }
        
        if (empty($carteIds)) {
            return redirect()->back()->with('error', 'Veuillez sélectionner au moins une carte.');
        }

        // Charger les cartes avec leurs relations
        $cartes = CarteScolaire::whereIn('id', $carteIds)
            ->with(['eleve.utilisateur', 'eleve.classe', 'emisePar'])
            ->orderBy('created_at', 'desc')
            ->get();

        // Diviser en pages de 8 cartes
        $cartesParPage = $cartes->chunk(8);
        
        // Ajouter des en-têtes pour empêcher le cache
        return response()
            ->view('cartes-scolaires.imprimer-plusieurs', compact('cartesParPage', 'cartes'))
            ->header('Cache-Control', 'no-cache, no-store, must-revalidate')
            ->header('Pragma', 'no-cache')
            ->header('Expires', '0');
    }


    /**
     * Renouveler une carte scolaire
     */
    public function renouveler(CarteScolaire $cartes_scolaire)
    {
        $cartes_scolaire->load(['eleve.utilisateur', 'eleve.classe', 'eleve.anneeScolaire']);
        $inscriptionActuelle = $cartes_scolaire->eleve
            ? $this->inscriptionAnneeEnCours($cartes_scolaire->eleve)
            : null;
        $anneeActive = AnneeScolaire::anneeActive();

        return view('cartes-scolaires.renouveler', compact('cartes_scolaire', 'inscriptionActuelle', 'anneeActive'));
    }

    /**
     * Traiter le renouvellement d'une carte
     */
    public function traiterRenouvellement(Request $request, CarteScolaire $cartes_scolaire)
    {
        $request->validate([
            'date_expiration' => 'required|date|after:today',
            'observations' => 'nullable|string|max:500'
        ]);

        try {
            $nouvelle = null;
            DB::transaction(function () use ($request, $cartes_scolaire, &$nouvelle) {
                $nouvelle = $this->creerCarteRenouvelee(
                    $cartes_scolaire,
                    $request->date_expiration,
                    $request->observations
                );
            });

            $nouvelle->load('eleve.classe');
            $classe = $nouvelle->eleve->classe->nom ?? 'non assignée';

            return redirect()->route('cartes-scolaires.index')
                ->with('success', 'Carte scolaire renouvelée pour la classe actuelle : ' . $classe . '.');

        } catch (\Exception $e) {
            return redirect()->back()
                ->with('error', 'Erreur lors du renouvellement : ' . $e->getMessage());
        }
    }

    /**
     * Renouveler plusieurs cartes à la fois (données actuelles des élèves).
     */
    public function renouvelerPlusieurs(Request $request)
    {
        $request->validate([
            'cartes' => 'nullable|array',
            'cartes.*' => 'integer|exists:cartes_scolaires,id',
            'classe_id' => 'required_if:toute_classe,1|nullable|exists:classes,id',
            'toute_classe' => 'nullable|boolean',
            'date_expiration' => 'required|date|after:today',
            'observations' => 'nullable|string|max:500',
        ], [
            'cartes.required_without' => 'Sélectionnez au moins une carte, ou une classe entière.',
            'date_expiration.after' => 'La date d\'expiration doit être postérieure à aujourd\'hui.',
        ]);

        $query = CarteScolaire::with(['eleve.utilisateur', 'eleve.classe'])
            ->whereIn('statut', ['active', 'expiree', 'suspendue']);

        if ($request->boolean('toute_classe') && $request->filled('classe_id')) {
            $annee = AnneeScolaire::anneeActive();
            $utilisateurs = Eleve::query()
                ->where('classe_id', $request->classe_id)
                ->where('actif', true)
                ->when($annee, function ($q) use ($annee) {
                    $q->where('annee_scolaire_id', $annee->id);
                })
                ->pluck('utilisateur_id');

            $eleveIds = Eleve::whereIn('utilisateur_id', $utilisateurs)->pluck('id');
            $query->whereIn('eleve_id', $eleveIds);
        } else {
            $ids = array_filter((array) $request->input('cartes', []));
            if ($ids === []) {
                return redirect()->back()->with('error', 'Veuillez sélectionner au moins une carte.');
            }
            $query->whereIn('id', $ids);
        }

        $cartes = $query->orderByDesc('date_emission')->get()->unique(function ($carte) {
            return $carte->eleve->utilisateur_id ?? ('eleve-' . $carte->eleve_id);
        });

        if ($cartes->isEmpty()) {
            return redirect()->back()->with('error', 'Aucune carte renouvelable dans la sélection (déjà annulées).');
        }

        $nouvellesIds = [];
        $ignores = [];

        try {
            DB::transaction(function () use ($request, $cartes, &$nouvellesIds, &$ignores) {
                foreach ($cartes as $carte) {
                    try {
                        $nouvelle = $this->creerCarteRenouvelee(
                            $carte,
                            $request->date_expiration,
                            $request->observations
                        );
                        $nouvellesIds[] = $nouvelle->id;
                    } catch (\RuntimeException $e) {
                        $ignores[] = $e->getMessage();
                    }
                }
            });
        } catch (\Exception $e) {
            return redirect()->back()->with('error', 'Erreur lors du renouvellement groupé : ' . $e->getMessage());
        }

        $count = count($nouvellesIds);
        if ($count === 0) {
            return redirect()->back()->with('error', 'Aucune carte renouvelée. ' . implode(' ', $ignores));
        }

        $message = $count . ' carte' . ($count > 1 ? 's' : '') . ' renouvelée' . ($count > 1 ? 's' : '') . ' avec la classe de l\'année en cours.';
        if ($ignores !== []) {
            $message .= ' Non renouvelées : ' . implode(' ', $ignores);
        }

        return redirect()->route('cartes-scolaires.index', ['statut' => 'active'])
            ->with('success', $message)
            ->with('nouvelles_cartes', $nouvellesIds);
    }

    /**
     * Annule l'ancienne carte et en crée une nouvelle avec les infos à jour de l'élève.
     */
    private function creerCarteRenouvelee(
        CarteScolaire $ancienne,
        string $dateExpiration,
        ?string $observations
    ): CarteScolaire {
        $ancienne->loadMissing(['eleve.utilisateur', 'eleve.classe']);
        $eleve = $ancienne->eleve;

        if (!$eleve || !$eleve->utilisateur) {
            throw new \RuntimeException('Élève introuvable pour la carte ' . $ancienne->numero_carte . '.');
        }

        $nom = trim(($eleve->utilisateur->prenom ?? '') . ' ' . ($eleve->utilisateur->nom ?? ''));
        $inscription = $this->inscriptionAnneeEnCours($eleve);

        if (!$inscription || !$inscription->utilisateur) {
            throw new \RuntimeException($nom . ' n\'est pas inscrit pour l\'année en cours.');
        }

        $aDejaUneCarte = CarteScolaire::where('eleve_id', $inscription->id)
            ->where('statut', 'active')
            ->where('id', '!=', $ancienne->id)
            ->exists();

        if ($aDejaUneCarte) {
            $classe = $inscription->classe->nom ?? 'l\'année en cours';
            throw new \RuntimeException($nom . ' a déjà une carte active en ' . $classe . '.');
        }

        $note = trim((string) $ancienne->observations);
        $ancienne->update([
            'statut' => 'annulee',
            'observations' => trim($note . "\nRenouvelée le " . now()->format('d/m/Y') . ' pour la classe actuelle.'),
        ]);

        $numeroCarte = CarteScolaire::genererNumeroCarte();
        $dateEmission = now()->toDateString();

        return CarteScolaire::create([
            'eleve_id' => $inscription->id,
            'numero_carte' => $numeroCarte,
            'date_emission' => $dateEmission,
            'date_expiration' => $dateExpiration,
            'statut' => 'active',
            'type_carte' => 'remplacement',
            'photo_path' => $inscription->utilisateur->photo_profil ?? null,
            'qr_code' => $this->genererQrCodeCarte($numeroCarte),
            'observations' => $observations,
            'emise_par' => auth()->id(),
        ]);
    }

    /**
     * Inscription de l'année scolaire active pour la même personne.
     * Après un passage (10e vers 11e), c'est une nouvelle ligne élève.
     */
    private function inscriptionAnneeEnCours(Eleve $eleve): ?Eleve
    {
        $annee = AnneeScolaire::anneeActive();

        $query = Eleve::with(['utilisateur', 'classe', 'anneeScolaire'])
            ->where('utilisateur_id', $eleve->utilisateur_id)
            ->where('actif', true);

        if ($annee) {
            $query->where('annee_scolaire_id', $annee->id);
        }

        return $query->orderByDesc('id')->first();
    }

    private function genererQrCodeCarte(string $numeroCarte): string
    {
        return (string) QrCode::format('svg')
            ->size(180)
            ->margin(1)
            ->errorCorrection('H')
            ->generate(route('cartes-scolaires.verifier', $numeroCarte));
    }

    /**
     * Élèves de l'année scolaire en cours, sans doublon (réinscription = une ligne par année).
     */
    private function elevesAnneeActive()
    {
        $query = Eleve::with(['utilisateur', 'classe'])->where('actif', true);

        $anneeActive = AnneeScolaire::anneeActive();
        if ($anneeActive) {
            $query->where('annee_scolaire_id', $anneeActive->id);
        }

        return $query->get()->unique('utilisateur_id')->values();
    }
}
