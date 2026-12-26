<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Enseignant;
use App\Models\Utilisateur;
use App\Models\Matiere;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use App\Services\ImageService;

class EnseignantController extends Controller
{
    /**
     * Service de gestion des images
     *
     * @var ImageService
     */
    protected $imageService;
    
    /**
     * Constructeur
     *
     * @param ImageService $imageService
     */
    public function __construct(ImageService $imageService)
    {
        $this->imageService = $imageService;
    }
    /**
     * Afficher la liste des enseignants
     */
    public function index(Request $request)
    {
        // Vérifier les permissions
        if (!auth()->user()->hasPermission('enseignants.view')) {
            return redirect()->back()->with('error', 'Vous n\'êtes pas autorisé, veuillez contacter l\'administrateur.');
        }

        $anneeScolaireActive = \App\Models\AnneeScolaire::where('active', true)->first();

        $query = Enseignant::with('utilisateur');

        if ($request->filled('annee_scolaire_id')) {
            $query->where('enseignants.annee_scolaire_id', $request->annee_scolaire_id);
        } elseif ($anneeScolaireActive) {
            $query->where('enseignants.annee_scolaire_id', $anneeScolaireActive->id);
        }

        if ($request->filled('search')) {
            $search = trim($request->search);
            $query->where(function ($q) use ($search) {
                $q->where('numero_employe', 'like', "%{$search}%")
                    ->orWhere('specialite', 'like', "%{$search}%")
                    ->orWhereHas('utilisateur', function ($userQuery) use ($search) {
                        $userQuery->where('nom', 'like', "%{$search}%")
                            ->orWhere('prenom', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%")
                            ->orWhere('telephone', 'like', "%{$search}%")
                            ->orWhere('name', 'like', "%{$search}%");
                    });
            });
        }

        if ($request->filled('specialite')) {
            $query->where('specialite', $request->specialite);
        }

        if ($request->filled('statut')) {
            $query->where('statut', $request->statut);
        }

        if ($request->filled('actif')) {
            $query->where('actif', $request->actif === '1');
        }

        if ($request->filled('sexe')) {
            $query->whereHas('utilisateur', function ($q) use ($request) {
                $q->where('sexe', $request->sexe);
            });
        }

        $enseignants = $query
            ->join('utilisateurs', 'enseignants.utilisateur_id', '=', 'utilisateurs.id')
            ->orderBy('utilisateurs.prenom', 'asc')
            ->orderBy('utilisateurs.nom', 'asc')
            ->select('enseignants.*')
            ->distinct()
            ->paginate(20)
            ->withQueryString();

        $specialitesQuery = Enseignant::query()
            ->whereNotNull('specialite')
            ->where('specialite', '!=', '');

        if ($request->filled('annee_scolaire_id')) {
            $specialitesQuery->where('annee_scolaire_id', $request->annee_scolaire_id);
        } elseif ($anneeScolaireActive) {
            $specialitesQuery->where('annee_scolaire_id', $anneeScolaireActive->id);
        }

        $specialites = $specialitesQuery
            ->distinct()
            ->orderBy('specialite')
            ->pluck('specialite');

        $anneesScolaires = \App\Models\AnneeScolaire::orderByDesc('date_debut')->get();

        return view('enseignants.index', compact('enseignants', 'specialites', 'anneesScolaires', 'anneeScolaireActive'));
    }

    /**
     * Afficher le formulaire d'ajout d'enseignant
     */
    public function create()
    {
        // Vérifier les permissions
        if (!auth()->user()->hasPermission('enseignants.create')) {
            return redirect()->back()->with('error', 'Vous n\'êtes pas autorisé, veuillez contacter l\'administrateur.');
        }
        $prochainNumeroEmploye = Enseignant::generateNextNumeroEmploye();

        return view('enseignants.create', compact('prochainNumeroEmploye'));
    }

    /**
     * Enregistrer un nouvel enseignant
     */
    public function store(Request $request)
    {
        $anneeScolaireActive = \App\Models\AnneeScolaire::where('active', true)->first();

        if (!$anneeScolaireActive) {
            return redirect()->back()
                ->withInput()
                ->with('error', 'Aucune année scolaire active trouvée.');
        }

        $adminExistant = Utilisateur::where('email', $request->email)->first();
        $lierAdmin = $adminExistant && $adminExistant->peutRecevoirProfilEnseignant();

        $request->validate([
            'nom' => 'required|string|max:255',
            'prenom' => 'required|string|max:255',
            'email' => [
                'required',
                'email',
                'max:191',
                $lierAdmin
                    ? Rule::unique('utilisateurs', 'email')->ignore($adminExistant->id)
                    : 'unique:utilisateurs,email',
            ],
            'telephone' => 'required|string|max:20',
            'adresse' => 'nullable|string|max:500',
            'date_naissance' => 'nullable|date',
            'lieu_naissance' => 'nullable|string|max:255',
            'sexe' => 'required|in:M,F',
            'photo_profil' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:2048|dimensions:min_width=100,min_height=100,max_width=2000,max_height=2000',
            'specialite' => 'required|string|max:255',
            'date_embauche' => 'required|date',
            'statut' => 'required|in:titulaire,contractuel,vacataire',
        ]);

        DB::transaction(function() use ($request, $anneeScolaireActive, $lierAdmin, $adminExistant) {
            $numeroEmploye = Enseignant::generateNextNumeroEmploye();

            if ($lierAdmin) {
                $utilisateur = $adminExistant;
                $utilisateur->update([
                    'telephone' => $request->telephone ?: $utilisateur->telephone,
                    'adresse' => $request->adresse ?: $utilisateur->adresse,
                    'date_naissance' => $request->date_naissance ?: $utilisateur->date_naissance,
                    'lieu_naissance' => $request->lieu_naissance ?: $utilisateur->lieu_naissance,
                    'sexe' => $request->sexe ?: $utilisateur->sexe,
                    'actif' => true,
                ]);
            } else {
                $utilisateur = Utilisateur::create([
                    'name' => $request->prenom . ' ' . $request->nom,
                    'nom' => $request->nom,
                    'prenom' => $request->prenom,
                    'email' => $request->email,
                    'password' => Hash::make('password123'),
                    'role' => 'teacher',
                    'telephone' => $request->telephone,
                    'adresse' => $request->adresse ?: null,
                    'date_naissance' => $request->date_naissance ?: null,
                    'lieu_naissance' => $request->lieu_naissance ?: null,
                    'sexe' => $request->sexe,
                    'actif' => true,
                ]);
            }

            if ($request->hasFile('photo_profil')) {
                $photoPath = $this->imageService->resizeAndSaveImage(
                    $request->file('photo_profil'),
                    'profile_images',
                    300,
                    300
                );
                $utilisateur->photo_profil = $photoPath;
                $utilisateur->save();
            }

            Enseignant::create([
                'utilisateur_id' => $utilisateur->id,
                'annee_scolaire_id' => $anneeScolaireActive->id,
                'numero_employe' => $numeroEmploye,
                'specialite' => $request->specialite,
                'date_embauche' => $request->date_embauche,
                'statut' => $request->statut,
                'actif' => true,
            ]);
        });

        return redirect()->route('enseignants.index')
            ->with('success', $lierAdmin
                ? 'Profil enseignant ajouté au compte administrateur existant. Un seul e-mail, un seul mot de passe.'
                : 'Enseignant ajouté avec succès. Mot de passe par défaut: password123');
    }

    /**
     * Afficher les détails d'un enseignant
     */
    public function show($id)
    {
        try {
            $enseignant = Enseignant::with([
                'utilisateur', 
                'matieres' => function($query) {
                    $query->where('actif', true)->pourAnneeActive();
                },
                'notes' => function($query) {
                    $query->with(['eleve.utilisateur', 'matiere']);
                },
                'emploisTemps' => function($query) {
                    $query->pourAnneeActive()
                        ->actif()
                        ->with(['matiere', 'classe']);
                }
            ])->findOrFail($id);
            
            // Vérifier que l'enseignant a un utilisateur associé
            if (!$enseignant->utilisateur) {
                return redirect()->route('enseignants.index')
                    ->with('error', 'Aucun utilisateur associé à cet enseignant.');
            }
            
            return view('enseignants.show', compact('enseignant'));
            
        } catch (\Exception $e) {
            \Log::error('Erreur lors de l\'affichage de l\'enseignant:', [
                'enseignant_id' => $id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            
            return redirect()->route('enseignants.index')
                ->with('error', 'Erreur lors du chargement des détails de l\'enseignant.');
        }
    }

    /**
     * Afficher le formulaire d'édition
     */
    public function edit(Enseignant $enseignant)
    {
        $enseignant->load(['utilisateur', 'matieres']);
        $matieres = Matiere::actif()->get();
        return view('enseignants.edit', compact('enseignant', 'matieres'));
    }

    /**
     * Afficher le formulaire de test d'édition
     */
    public function testEdit(Enseignant $enseignant)
    {
        $enseignant->load(['utilisateur', 'matieres']);
        return view('enseignants.test-edit', compact('enseignant'));
    }

    /**
     * Supprimer la photo de profil d'un enseignant
     */
    public function deletePhoto(Enseignant $enseignant)
    {
        
        $utilisateur = $enseignant->utilisateur;
        
        if ($utilisateur && $utilisateur->photo_profil) {
            // Supprimer l'ancienne photo
            $this->imageService->deleteImage($utilisateur->photo_profil);
            
            // Mettre à jour l'utilisateur
            $utilisateur->photo_profil = null;
            $utilisateur->save();
            
            return redirect()->back()->with('success', 'Photo de profil supprimée avec succès');
        }
        
        return redirect()->back()->with('error', 'Aucune photo de profil à supprimer');
    }
    
    /**
     * Mettre à jour un enseignant
     */
    public function update(Request $request, Enseignant $enseignant)
    {
        // Debug: Log de la requête
        \Log::info('=== DÉBUT MISE À JOUR ENSEIGNANT ===', [
            'enseignant_id' => $enseignant->id,
            'user_id' => auth()->id(),
            'user_role' => auth()->user() ? auth()->user()->role : 'NULL',
            'user_email' => auth()->user() ? auth()->user()->email : 'NULL',
            'request_method' => $request->method(),
            'request_url' => $request->url(),
            'request_data' => $request->all(),
            'session_id' => session()->getId(),
            'auth_check' => auth()->check()
        ]);
        
        // Vérifier l'authentification
        if (!auth()->check()) {
            \Log::warning('Utilisateur non authentifié lors de la mise à jour enseignant', [
                'enseignant_id' => $enseignant->id,
                'ip' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'session_id' => session()->getId()
            ]);
            
            // Forcer la déconnexion
            auth()->logout();
            session()->invalidate();
            session()->regenerateToken();
            
            return redirect()->route('enseignants.index')->with('error', 'Votre session a expiré. Veuillez vous reconnecter.');
        }
        
        // Debug: Afficher un message dans la réponse
        session()->flash('debug', 'Méthode update appelée avec succès !');
        session()->flash('info', 'Contrôleur atteint - Utilisateur: ' . auth()->user()->email . ' - Rôle: ' . auth()->user()->role);
        
        // Vérifier les permissions
        if (!auth()->user()->hasPermission('enseignants.edit')) {
            \Log::warning('Permission refusée pour la mise à jour enseignant', [
                'user_id' => auth()->id(),
                'user_role' => auth()->user()->role
            ]);
            return redirect()->route('enseignants.index')->with('error', 'Vous n\'êtes pas autorisé, veuillez contacter l\'administrateur.');
        }
        
        $enseignant->load('utilisateur');
        
        $request->validate([
            'nom' => 'required|string|max:255|min:2',
            'prenom' => 'required|string|max:255|min:2',
            'email' => 'required|email|max:191|unique:utilisateurs,email,' . $enseignant->utilisateur_id,
            'telephone' => 'required|string|max:20|regex:/^[0-9+\-\s()]+$/',
            'adresse' => 'nullable|string|max:500',
            'date_naissance' => 'required|date|before:today',
            'lieu_naissance' => 'nullable|string|max:255',
            'sexe' => 'required|in:M,F',
            'photo_profil' => 'nullable|image|mimes:jpeg,png,jpg,gif,svg|max:2048',
            'numero_employe' => [
                'nullable',
                'string',
                'max:50',
                Rule::unique('enseignants', 'numero_employe')
                    ->where('annee_scolaire_id', $enseignant->annee_scolaire_id)
                    ->ignore($enseignant->id),
            ],
            'specialite' => 'nullable|string|max:255',
            'date_embauche' => 'nullable|date|before_or_equal:today',
            'statut' => 'required|in:titulaire,contractuel,vacataire',
            'matieres' => 'nullable|array',
            'matieres.*' => 'exists:matieres,id',
        ], [
            'nom.required' => 'Le nom est obligatoire.',
            'nom.min' => 'Le nom doit contenir au moins 2 caractères.',
            'prenom.required' => 'Le prénom est obligatoire.',
            'prenom.min' => 'Le prénom doit contenir au moins 2 caractères.',
            'email.required' => 'L\'email est obligatoire.',
            'email.email' => 'L\'email doit être valide.',
            'email.unique' => 'Cet email est déjà utilisé.',
            'telephone.regex' => 'Le numéro de téléphone n\'est pas valide.',
            'date_naissance.required' => 'La date de naissance est obligatoire.',
            'date_naissance.date' => 'La date de naissance doit être valide.',
            'date_naissance.before' => 'La date de naissance doit être antérieure à aujourd\'hui.',
            'sexe.required' => 'Le sexe est obligatoire.',
            'sexe.in' => 'Le sexe doit être Masculin ou Féminin.',
            'photo_profil.image' => 'Le fichier doit être une image.',
            'photo_profil.mimes' => 'L\'image doit être au format jpeg, png, jpg, gif ou svg.',
            'photo_profil.max' => 'L\'image ne doit pas dépasser 2MB.',
            'numero_employe.unique' => 'Ce numéro d\'employé est déjà utilisé.',
            'date_embauche.date' => 'La date d\'embauche doit être valide.',
            'date_embauche.before_or_equal' => 'La date d\'embauche ne peut pas être future.',
            'statut.required' => 'Le statut est obligatoire.',
            'statut.in' => 'Le statut doit être titulaire, contractuel ou vacataire.',
            'matieres.array' => 'Les matières doivent être sélectionnées correctement.',
            'matieres.*.exists' => 'Une ou plusieurs matières sélectionnées n\'existent pas.',
        ]);

        try {
            DB::transaction(function() use ($request, $enseignant) {
                // Mettre à jour l'utilisateur
                $enseignant->utilisateur->update([
                    'nom' => $request->nom,
                    'prenom' => $request->prenom,
                    'name' => $request->prenom . ' ' . $request->nom,
                    'email' => $request->email,
                    'telephone' => $request->telephone,
                    'adresse' => $request->adresse,
                    'date_naissance' => $request->date_naissance,
                    'lieu_naissance' => $request->lieu_naissance,
                    'sexe' => $request->sexe,
                ]);

                // Mettre à jour l'enseignant
                $enseignant->update([
                    'numero_employe' => $request->numero_employe,
                    'specialite' => $request->specialite,
                    'date_embauche' => $request->date_embauche,
                    'statut' => $request->statut,
                ]);
                
                // Gérer l'upload de la photo de profil
                if ($request->hasFile('photo_profil')) {
                    // Supprimer l'ancienne photo si elle existe
                    if ($enseignant->utilisateur->photo_profil) {
                        Storage::disk('public')->delete($enseignant->utilisateur->photo_profil);
                    }
                    
                    $photoPath = $request->file('photo_profil')->store('profile_images', 'public');
                    $enseignant->utilisateur->photo_profil = $photoPath;
                    $enseignant->utilisateur->save();
                    
                    // Synchroniser l'image pour XAMPP
                    \App\Helpers\ImageSyncHelper::syncImage($photoPath);
                }

                // Synchroniser les matières
                if ($request->has('matieres')) {
                    $enseignant->matieres()->sync($request->matieres);
                } else {
                    $enseignant->matieres()->detach();
                }
            });

            \Log::info('Enseignant mis à jour avec succès', [
                'enseignant_id' => $enseignant->id,
                'user_id' => auth()->id(),
                'nouveau_nom' => $enseignant->utilisateur->nom,
                'nouveau_prenom' => $enseignant->utilisateur->prenom
            ]);
            
            // Vider tous les caches pour s'assurer que les données sont fraîches
            \Cache::flush();
            \DB::flushQueryLog();
            
            // Recharger l'enseignant pour s'assurer que les données sont à jour
            $enseignant->refresh();
            $enseignant->load('utilisateur');
            
            \Log::info('Données après refresh', [
                'enseignant_id' => $enseignant->id,
                'nom_apres_refresh' => $enseignant->utilisateur->nom,
                'prenom_apres_refresh' => $enseignant->utilisateur->prenom
            ]);
            
            // Après modification, revenir à la liste des enseignants
            $response = redirect()->route('enseignants.index')
                ->with('success', 'Enseignant mis à jour avec succès');
            
            // Ajouter des headers pour empêcher la mise en cache
            $response->headers->set('Cache-Control', 'no-cache, no-store, must-revalidate');
            $response->headers->set('Pragma', 'no-cache');
            $response->headers->set('Expires', '0');
            
            return $response;
                
        } catch (\Illuminate\Validation\ValidationException $e) {
            // Gestion spécifique des erreurs de validation
            \Log::warning('Erreur de validation lors de la mise à jour enseignant', [
                'enseignant_id' => $enseignant->id,
                'errors' => $e->errors()
            ]);
            
            return redirect()->back()
                ->withErrors($e->errors())
                ->withInput();
                
        } catch (\Exception $e) {
            // Gestion des autres erreurs
            \Log::error('Erreur lors de la mise à jour enseignant', [
                'enseignant_id' => $enseignant->id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            
            return redirect()->route('enseignants.index')
                ->with('error', 'Erreur lors de la mise à jour de l\'enseignant. Veuillez réessayer.');
        }
    }

    /**
     * Test de modification d'enseignant
     */
    public function testUpdate(Request $request, Enseignant $enseignant)
    {
        \Log::info('=== TEST DE MODIFICATION ENSEIGNANT ===');
        \Log::info('Données reçues:', $request->all());
        \Log::info('Enseignant ID:', $enseignant->id);
        
        try {
            // Récupérer les données actuelles
            $enseignant->load('utilisateur');
            $ancienNom = $enseignant->utilisateur->nom;
            $ancienPrenom = $enseignant->utilisateur->prenom;
            
            \Log::info('Données actuelles:', [
                'ancien_nom' => $ancienNom,
                'ancien_prenom' => $ancienPrenom
            ]);
            
            // Créer des valeurs de test
            $timestamp = now()->format('His');
            $nouveauNom = $ancienNom . '_TEST_' . $timestamp;
            $nouveauPrenom = $ancienPrenom . '_TEST';
            
            \Log::info('Nouvelles valeurs de test:', [
                'nouveau_nom' => $nouveauNom,
                'nouveau_prenom' => $nouveauPrenom
            ]);
            
            // Effectuer la modification
            $enseignant->utilisateur->update([
                'nom' => $nouveauNom,
                'prenom' => $nouveauPrenom,
                'name' => $nouveauPrenom . ' ' . $nouveauNom
            ]);
            
            \Log::info('Modification effectuée avec succès');
            
            // Recharger pour vérifier
            $enseignant->refresh();
            $enseignant->load('utilisateur');
            
            \Log::info('Données après modification:', [
                'nom_apres' => $enseignant->utilisateur->nom,
                'prenom_apres' => $enseignant->utilisateur->prenom
            ]);
            
            // Restaurer les valeurs originales
            $enseignant->utilisateur->update([
                'nom' => $ancienNom,
                'prenom' => $ancienPrenom,
                'name' => $ancienPrenom . ' ' . $ancienNom
            ]);
            
            \Log::info('Valeurs restaurées');
            
            if ($request->wantsJson() || $request->has('test_ajax')) {
                return response()->json([
                    'success' => true,
                    'message' => 'Test de modification réussi !',
                    'ancien_nom' => $ancienNom,
                    'ancien_prenom' => $ancienPrenom,
                    'nouveau_nom' => $nouveauNom,
                    'nouveau_prenom' => $nouveauPrenom
                ]);
            }
            
            return redirect()->route('enseignants.edit', $enseignant)
                ->with('success', 'Test de modification réussi ! Vérifiez les logs pour plus de détails.');
                
        } catch (\Exception $e) {
            \Log::error('Erreur lors du test de modification:', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            
            return redirect()->route('enseignants.edit', $enseignant)
                ->with('error', 'Erreur lors du test: ' . $e->getMessage());
        }
    }

    /**
     * Supprimer un enseignant
     */
    public function destroy($id)
    {
        
        $enseignant = Enseignant::findOrFail($id);
        
        DB::transaction(function() use ($enseignant) {
            // Détacher les matières
            $enseignant->matieres()->detach();
            
            // Désactiver au lieu de supprimer
            $enseignant->update(['actif' => false]);
            if ($enseignant->utilisateur && !$enseignant->utilisateur->aProfilPersonnelAdmin() && !$enseignant->utilisateur->isAdmin()) {
                $enseignant->utilisateur->update(['actif' => false]);
            }
        });

        return redirect()->route('enseignants.index')
            ->with('success', 'Enseignant désactivé avec succès');
    }

    /**
     * Réinitialiser le mot de passe
     */
    public function resetPassword($id)
    {
        $enseignant = Enseignant::findOrFail($id);
        $newPassword = 'password123';
        
        $enseignant->utilisateur->update([
            'password' => Hash::make($newPassword)
        ]);

        return redirect()->back()
            ->with('success', 'Mot de passe réinitialisé: ' . $newPassword);
    }

    /**
     * Afficher la photo de l'enseignant
     */
    public function showPhoto(Enseignant $enseignant)
    {
        if (!$enseignant->utilisateur->photo_profil) {
            abort(404, 'Photo non trouvée');
        }

        $photoPath = storage_path('app/public/' . $enseignant->utilisateur->photo_profil);
        
        if (!file_exists($photoPath)) {
            abort(404, 'Fichier photo non trouvé');
        }

        return response()->file($photoPath);
    }

    /**
     * Réactiver un enseignant
     */
    public function reactivate($id)
    {
        $enseignant = Enseignant::findOrFail($id);
        
        DB::transaction(function() use ($enseignant) {
            // Réactiver l'enseignant et l'utilisateur
            $enseignant->update(['actif' => true]);
            $enseignant->utilisateur->update(['actif' => true]);
        });

        return redirect()->back()->with('success', 'Enseignant réactivé avec succès');
    }

    /**
     * Supprimer définitivement un enseignant
     */
    public function deletePermanently(Enseignant $enseignant)
    {
        try {
            // Charger l'utilisateur avant la transaction
            $utilisateur = $enseignant->utilisateur;
            $enseignantId = $enseignant->id;
            
            DB::transaction(function() use ($enseignant, $utilisateur, $enseignantId) {
                \Log::info('Début de la suppression de l\'enseignant ID: ' . $enseignantId);
                
                // Détacher les matières associées
                $matieresCount = $enseignant->matieres()->count();
                $enseignant->matieres()->detach();
                \Log::info("Matières détachées: {$matieresCount}");
                
                // Supprimer les notes associées
                $notesCount = $enseignant->notes()->count();
                DB::table('notes')->where('enseignant_id', $enseignantId)->delete();
                \Log::info("Notes supprimées: {$notesCount}");
                
                // Supprimer les emplois du temps associés
                $emploisCount = $enseignant->emploisTemps()->count();
                DB::table('emplois_temps')->where('enseignant_id', $enseignantId)->delete();
                \Log::info("Emplois du temps supprimés: {$emploisCount}");
                
                // Supprimer les salaires associés
                $salairesCount = $enseignant->salairesEnseignants()->count();
                DB::table('salaires_enseignants')->where('enseignant_id', $enseignantId)->delete();
                \Log::info("Salaires supprimés: {$salairesCount}");
                
                // Supprimer les cartes associées
                $cartesCount = $enseignant->cartesEnseignants()->count();
                DB::table('cartes_enseignants')->where('enseignant_id', $enseignantId)->delete();
                \Log::info("Cartes supprimées: {$cartesCount}");
                
                $gardeCompteAdmin = $utilisateur && ($utilisateur->aProfilPersonnelAdmin() || $utilisateur->isAdmin() || $utilisateur->isSuperAdmin());

                if (!$gardeCompteAdmin && $utilisateur && $utilisateur->photo_profil) {
                    try {
                        if (Storage::disk('public')->exists($utilisateur->photo_profil)) {
                            Storage::disk('public')->delete($utilisateur->photo_profil);
                            \Log::info('Photo de profil supprimée');
                        }
                    } catch (\Exception $e) {
                        \Log::warning('Erreur lors de la suppression de la photo: ' . $e->getMessage());
                    }
                }
                
                // Supprimer l'enseignant directement avec DB
                \Log::info('Tentative de suppression de l\'enseignant ID: ' . $enseignantId);
                $deletedRows = DB::table('enseignants')->where('id', $enseignantId)->delete();
                \Log::info('Nombre de lignes supprimées (enseignant): ' . $deletedRows);
                
                if ($deletedRows === 0) {
                    throw new \Exception('Aucune ligne enseignante n\'a été supprimée');
                }
                
                if ($utilisateur && !$gardeCompteAdmin) {
                    $utilisateurId = $utilisateur->id;
                    \Log::info('Tentative de suppression de l\'utilisateur ID: ' . $utilisateurId);
                    $utilisateurDeletedRows = DB::table('utilisateurs')->where('id', $utilisateurId)->delete();
                    \Log::info('Nombre de lignes supprimées (utilisateur): ' . $utilisateurDeletedRows);
                    if ($utilisateurDeletedRows === 0) {
                        \Log::warning('La suppression de l\'utilisateur a échoué pour l\'enseignant ID: ' . $enseignantId);
                    }
                }
                
                \Log::info('Fin de la suppression de l\'enseignant ID: ' . $enseignantId);
            });

            // Vérifier que l'enseignant a bien été supprimé
            $enseignantVerif = Enseignant::find($enseignantId);
            if ($enseignantVerif) {
                throw new \Exception('L\'enseignant existe encore après la suppression');
            }

            return redirect()->route('enseignants.index')
                ->with('success', 'Enseignant supprimé définitivement avec succès');
        } catch (\Exception $e) {
            \Log::error('Erreur lors de la suppression de l\'enseignant: ' . $e->getMessage(), [
                'enseignant_id' => $enseignantId ?? null,
                'trace' => $e->getTraceAsString()
            ]);

            return redirect()->route('enseignants.index')
                ->with('error', 'Erreur lors de la suppression de l\'enseignant: ' . $e->getMessage());
        }
    }

    /**
     * Afficher le formulaire de modification simplifiée d'un enseignant
     */
    public function editSimple(Enseignant $enseignant)
    {
        try {
            // Charger l'enseignant avec ses relations
            $enseignant->load(['utilisateur', 'matieres']);
            
            // Charger les matières disponibles
            $matieres = Matiere::orderBy('nom')->get();
            
            return view('enseignants.edit-simple', compact('enseignant', 'matieres'));
        } catch (\Exception $e) {
            \Log::error('Erreur lors de l\'affichage du formulaire de modification simplifiée: ' . $e->getMessage());
            return redirect()->route('enseignants.index')
                ->with('error', 'Erreur lors du chargement du formulaire de modification');
        }
    }

    /**
     * Mettre à jour un enseignant (version simplifiée)
     */
    public function updateSimple(Request $request, Enseignant $enseignant)
    {
        // Pour éviter deux logiques différentes, on réutilise la même mise à jour
        // complète que la méthode update(), ce qui garantit que toutes les
        // informations visibles dans le formulaire simple sont bien enregistrées.
        return $this->update($request, $enseignant);
    }

    /**
     * Afficher la page de réinscription des enseignants
     */
    public function showReinscription(Request $request)
    {
        // Vérifier les permissions
        if (!auth()->user()->hasPermission('enseignants.create')) {
            return redirect()->back()->with('error', 'Vous n\'êtes pas autorisé, veuillez contacter l\'administrateur.');
        }

        // Récupérer l'année scolaire active
        $anneeScolaireActive = \App\Models\AnneeScolaire::where('active', true)->first();
        
        if (!$anneeScolaireActive) {
            return redirect()->route('enseignants.index')
                ->with('error', 'Aucune année scolaire active trouvée.');
        }

        // Récupérer toutes les années scolaires sauf l'active pour le filtre
        $anneesPassees = \App\Models\AnneeScolaire::where('active', false)
            ->orderBy('date_debut', 'desc')
            ->get();

        // Récupérer les enseignants des années passées
        $query = Enseignant::with(['utilisateur'])
            ->where('annee_scolaire_id', '!=', $anneeScolaireActive->id)
            ->whereNotNull('annee_scolaire_id')
            ->whereNotIn('utilisateur_id', function($q) use ($anneeScolaireActive) {
                $q->select('utilisateur_id')
                  ->from('enseignants')
                  ->where('annee_scolaire_id', $anneeScolaireActive->id);
            });

        // Appliquer les filtres
        if ($request->filled('search')) {
            $search = $request->search;
            $query->whereHas('utilisateur', function($q) use ($search) {
                $q->where('nom', 'LIKE', "%{$search}%")
                  ->orWhere('prenom', 'LIKE', "%{$search}%");
            });
        }

        if ($request->filled('numero_employe')) {
            $query->where('numero_employe', 'LIKE', "%{$request->numero_employe}%");
        }

        if ($request->filled('annee_scolaire_id')) {
            $query->where('annee_scolaire_id', $request->annee_scolaire_id);
        }

        // Nombre d'éléments par page
        $perPage = $request->get('per_page', 20);
        $perPage = in_array($perPage, [10, 20, 50, 100]) ? $perPage : 20;

        // Pagination
        $enseignantsPassees = $query->join('utilisateurs', 'enseignants.utilisateur_id', '=', 'utilisateurs.id')
            ->orderBy('utilisateurs.prenom', 'asc')
            ->orderBy('utilisateurs.nom', 'asc')
            ->select('enseignants.*')
            ->paginate($perPage)
            ->appends($request->query());

        return view('enseignants.reinscription', compact(
            'enseignantsPassees',
            'anneesPassees',
            'anneeScolaireActive'
        ));
    }

    /**
     * Traiter la réinscription des enseignants sélectionnés
     */
    public function processReinscription(Request $request)
    {
        // Vérifier les permissions
        if (!auth()->user()->hasPermission('enseignants.create')) {
            return redirect()->back()->with('error', 'Vous n\'êtes pas autorisé, veuillez contacter l\'administrateur.');
        }

        $request->validate([
            'enseignants_ids' => 'required|array|min:1',
            'enseignants_ids.*' => 'exists:enseignants,id',
        ]);

        $anneeScolaireActive = \App\Models\AnneeScolaire::where('active', true)->first();

        if (!$anneeScolaireActive) {
            return redirect()->back()->with('error', 'Aucune année scolaire active trouvée.');
        }

        $enseignantsReinscris = 0;
        $erreurs = [];

        DB::transaction(function() use ($request, $anneeScolaireActive, &$enseignantsReinscris, &$erreurs) {
            foreach ($request->enseignants_ids as $enseignantId) {
                try {
                    $ancienEnseignant = Enseignant::with(['utilisateur', 'matieres'])
                        ->findOrFail($enseignantId);

                    // Vérifier si l'enseignant n'est pas déjà inscrit cette année
                    $dejaInscrit = Enseignant::where('utilisateur_id', $ancienEnseignant->utilisateur_id)
                        ->where('annee_scolaire_id', $anneeScolaireActive->id)
                        ->exists();

                    if ($dejaInscrit) {
                        $erreurs[] = "L'enseignant {$ancienEnseignant->utilisateur->nom} {$ancienEnseignant->utilisateur->prenom} est déjà inscrit cette année.";
                        continue;
                    }

                    // GARDER le numero_employe - La contrainte unique permet maintenant
                    // le même numero_employe dans différentes années scolaires
                    $numeroEmploye = $ancienEnseignant->numero_employe;

                    // Créer la nouvelle inscription
                    $nouvelEnseignant = Enseignant::create([
                        'utilisateur_id' => $ancienEnseignant->utilisateur_id,
                        'numero_employe' => $numeroEmploye,
                        'date_embauche' => $ancienEnseignant->date_embauche,
                        'specialite' => $ancienEnseignant->specialite,
                        'statut' => $ancienEnseignant->statut,
                        'salaire' => $ancienEnseignant->salaire,
                        'qualifications' => $ancienEnseignant->qualifications,
                        'annee_scolaire_id' => $anneeScolaireActive->id,
                        'actif' => true,
                    ]);

                    // Copier les matières
                    if ($ancienEnseignant->matieres->count() > 0) {
                        $nouvelEnseignant->matieres()->attach($ancienEnseignant->matieres->pluck('id'));
                    }

                    $enseignantsReinscris++;

                } catch (\Exception $e) {
                    $erreurs[] = "Erreur lors de la réinscription de l'enseignant ID {$enseignantId}: " . $e->getMessage();
                }
            }
        });

        $message = "{$enseignantsReinscris} enseignant(s) réinscrit(s) avec succès.";
        if (!empty($erreurs)) {
            $message .= " Erreurs: " . implode(', ', $erreurs);
        }

        return redirect()->route('enseignants.index')
            ->with($enseignantsReinscris > 0 ? 'success' : 'error', $message);
    }
}

