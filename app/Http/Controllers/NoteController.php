<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Note;
use App\Models\Eleve;
use App\Models\Classe;
use App\Models\Matiere;
use App\Models\Enseignant;
use App\Models\TestMensuel;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use SimpleSoftwareIO\QrCode\Facades\QrCode;
use Barryvdh\DomPDF\Facade\Pdf;

class NoteController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware('classe.cycle'),
        ];
    }
    /**
     * Afficher la liste des classes pour sélection
     */
    public function index()
    {
        // Vérifier les permissions
        if (!auth()->user()->hasPermission('notes.view')) {
            return redirect()->back()->with('error', 'Vous n\'êtes pas autorisé, veuillez contacter l\'administrateur.');
        }
        $user = auth()->user();
        
        // Récupérer l'année scolaire active pour filtrer les données
        $anneeScolaireActive = \App\Models\AnneeScolaire::where('active', true)->first();
        
        if ($user->isAdmin() || $user->role === 'personnel_admin') {
            // Admin et Personnel Admin voient toutes les classes de l'année active
            $classes = Classe::actif()->visiblesPourUtilisateur()
                ->whereHas('eleves', function($query) use ($anneeScolaireActive) {
                    if ($anneeScolaireActive) {
                        $query->where('annee_scolaire_id', $anneeScolaireActive->id);
                    }
                })
                ->with(['eleves' => function($query) use ($anneeScolaireActive) {
                    if ($anneeScolaireActive) {
                        $query->where('annee_scolaire_id', $anneeScolaireActive->id);
                    }
                }])
                ->get();
        } else if ($user->isTeacher()) {
            // Enseignant voit seulement ses classes de l'année active (via emplois du temps)
            $enseignant = $user->enseignant;
            $classes = Classe::actif()->visiblesPourUtilisateur()
                ->whereHas('emploisTemps', function($query) use ($enseignant) {
                    $query->where('enseignant_id', $enseignant->id)->actif()->pourAnneeActive();
                })
                ->whereHas('eleves', function($query) use ($anneeScolaireActive) {
                    if ($anneeScolaireActive) {
                        $query->where('annee_scolaire_id', $anneeScolaireActive->id);
                    }
                })
                ->with(['eleves' => function($query) use ($anneeScolaireActive) {
                    if ($anneeScolaireActive) {
                        $query->where('annee_scolaire_id', $anneeScolaireActive->id);
                    }
                }])
                ->get();
        } else {
            $classes = collect();
        }
        
        return view('notes.index', compact('classes'));
    }

    /**
     * Afficher le formulaire de saisie des notes pour une classe
     */
    public function saisir($classeId)
    {
        $user = auth()->user();
        
        // Récupérer l'année scolaire active pour filtrer les données
        $anneeScolaireActive = \App\Models\AnneeScolaire::where('active', true)->first();
        
        $classe = Classe::findOrFail($classeId);
        
        // Récupérer les élèves triés par prénom puis nom
        $elevesQuery = \App\Models\Eleve::where('eleves.classe_id', $classe->id)
            ->where('eleves.actif', true);
            
        if ($anneeScolaireActive) {
            $elevesQuery->where('eleves.annee_scolaire_id', $anneeScolaireActive->id);
        }
        
        $eleves = $elevesQuery->join('utilisateurs', 'eleves.utilisateur_id', '=', 'utilisateurs.id')
            ->orderBy('utilisateurs.prenom', 'asc')
            ->orderBy('utilisateurs.nom', 'asc')
            ->select('eleves.*')
            ->with('utilisateur')
            ->get();
        
        // Ajouter l'attribut nom_complet pour compatibilité
        $eleves->each(function($eleve) {
            $eleve->nom_complet = $eleve->utilisateur->prenom . ' ' . $eleve->utilisateur->nom;
        });
        
        // Assigner les élèves triés à la classe
        $classe->setRelation('eleves', $eleves);
        
        // Vérifier les permissions
        if ($user->isTeacher()) {
            $enseignant = $user->enseignant;
            
            // Vérifier que l'enseignant enseigne dans cette classe
            $hasAccess = $classe->emploisTemps()->where('enseignant_id', $enseignant->id)->actif()->pourAnneeActive()->exists();
                
            if (!$hasAccess) {
                abort(403, 'Vous n\'avez pas accès à cette classe.');
            }
            
            // Enseignant : matières de cette classe selon l'emploi du temps
            $matieres = Matiere::actif()
                ->whereHas('emploisTemps', function ($query) use ($enseignant, $classe) {
                    $query->where('enseignant_id', $enseignant->id)
                        ->where('classe_id', $classe->id)
                        ->actif()->pourAnneeActive();
                })
                ->orderBy('nom')
                ->get();
                
            $enseignants = collect([$enseignant])->map(function($enseignant) {
                $enseignant->nom_complet = $enseignant->utilisateur->nom . ' ' . $enseignant->utilisateur->prenom;
                return $enseignant;
            });
        } elseif ($user->isAdmin() || $user->role === 'personnel_admin') {
            // Admin et Personnel Admin voient seulement les enseignants qui enseignent dans cette classe
            $enseignants = \App\Models\Enseignant::with(['utilisateur', 'emploisTemps.matiere'])
                ->pourAnneeActive()
                ->whereHas('emploisTemps', function($query) use ($classe) {
                    $query->where('classe_id', $classe->id)
                          ->where('actif', true);
                })
                ->get()
                ->map(function($enseignant) use ($classe) {
                    $enseignant->nom_complet = $enseignant->utilisateur->prenom . ' ' . $enseignant->utilisateur->nom;
                    // Ajouter les matières enseignées par cet enseignant dans cette classe
                    $enseignant->matieres_classe = $enseignant->emploisTemps
                        ->where('classe_id', $classe->id)
                        ->where('actif', true)
                        ->pluck('matiere_id')
                        ->unique()
                        ->toArray();
                    return $enseignant;
                });
            
            // Matières de cette classe selon l'emploi du temps
            $matieres = Matiere::actif()
                ->whereHas('emploisTemps', function ($query) use ($classe) {
                    $query->where('classe_id', $classe->id)->where('actif', true);
                })
                ->orderBy('nom')
                ->get();
        } else {
            abort(403, 'Vous n\'avez pas accès à cette fonctionnalité.');
        }
        
        // Récupérer les notes existantes pour cette classe de l'année active
        $notesExistantes = Note::whereHas('eleve', function($query) use ($classeId, $anneeScolaireActive) {
            $query->where('classe_id', $classeId);
            if ($anneeScolaireActive) {
                $query->where('annee_scolaire_id', $anneeScolaireActive->id);
            }
        })->with(['matiere', 'enseignant'])->get()->groupBy(['eleve_id', 'matiere_id']);

        $notesMensuellesCarte = [];
        $anneeDebutNotesMensuelles = null;
        if ($anneeScolaireActive && !$classe->isPrimaire()) {
            $notesMensuellesCarte = TestMensuel::carteNotesMensuellesPourClasse((int) $classe->id, $anneeScolaireActive);
            $anneeDebutNotesMensuelles = (int) optional($anneeScolaireActive->date_debut)->year;
        }

        return view('notes.saisir', compact(
            'classe',
            'matieres',
            'enseignants',
            'notesExistantes',
            'notesMensuellesCarte',
            'anneeDebutNotesMensuelles'
        ));
    }

    /**
     * Afficher le formulaire de saisie des notes pour les enseignants (vue simplifiée)
     */
    public function teacherSaisir($classeId)
    {
        $user = auth()->user();
        
        // Récupérer l'année scolaire active pour filtrer les données
        $anneeScolaireActive = \App\Models\AnneeScolaire::where('active', true)->first();
        
        $classe = Classe::findOrFail($classeId);
        
        // Récupérer les élèves triés par prénom puis nom
        $elevesQuery = \App\Models\Eleve::where('eleves.classe_id', $classe->id)
            ->where('eleves.actif', true);
            
        if ($anneeScolaireActive) {
            $elevesQuery->where('eleves.annee_scolaire_id', $anneeScolaireActive->id);
        }
        
        $eleves = $elevesQuery->join('utilisateurs', 'eleves.utilisateur_id', '=', 'utilisateurs.id')
            ->orderBy('utilisateurs.prenom', 'asc')
            ->orderBy('utilisateurs.nom', 'asc')
            ->select('eleves.*')
            ->with('utilisateur')
            ->get();
        
        // Assigner les élèves triés à la classe
        $classe->setRelation('eleves', $eleves);
        
        // Vérifier que l'enseignant enseigne dans cette classe
        $enseignant = $user->enseignant;
        $hasAccess = $classe->emploisTemps()->where('enseignant_id', $enseignant->id)->actif()->pourAnneeActive()->exists();
            
        if (!$hasAccess) {
            abort(403, 'Vous n\'avez pas accès à cette classe.');
        }
        
        // Enseignant voit seulement ses matières assignées dans son emploi du temps pour cette classe
        $emploisTempsQuery = \App\Models\EmploiTemps::where('enseignant_id', $enseignant->id)
            ->where('classe_id', $classe->id)
            ->where('actif', true)->pourAnneeActive();
            
        // Debug de la requête
        \Log::error('Requête emplois du temps: ' . $emploisTempsQuery->toSql());
        \Log::error('Bindings: ' . json_encode($emploisTempsQuery->getBindings()));
        
        $emploisTemps = $emploisTempsQuery->get();
        \Log::error('Emplois du temps trouvés: ' . $emploisTemps->count());
        \Log::error('Emplois du temps data: ', $emploisTemps->toArray());
        
        $matiereIds = $emploisTemps->pluck('matiere_id')->unique();
        
        // Si aucun emploi du temps trouvé, forcer un tableau vide
        if ($matiereIds->isEmpty()) {
            $matieres = collect([]);
            // Message pour l'enseignant
            session()->flash('warning', '⚠️ Aucune matière assignée dans votre emploi du temps pour cette classe. Veuillez contacter l\'administration pour configurer votre emploi du temps.');
            
            // Debug forcé
            \Log::error('AUCUN EMPLOI DU TROUVÉ - Matières forcées à vide');
        } else {
            $matieres = \App\Models\Matiere::whereIn('id', $matiereIds)->get();
            \Log::error('EMPLOIS DU TROUVÉS - Matières filtrées: ' . $matieres->count());
        }
            
        // Debug simple qui s'affiche toujours
        \Log::error('=== DEBUG TEACHER SAISIR ===');
        \Log::error('Enseignant ID: ' . $enseignant->id);
        \Log::error('Classe ID: ' . $classe->id);
        \Log::error('Matières count: ' . $matieres->count());
        \Log::error('Matières: ' . $matieres->pluck('nom')->implode(', '));
        \Log::error('=== FIN DEBUG ===');
        
        // Log de débogage
        \Log::info('Enseignant: ' . $enseignant->id . ' - Classe: ' . $classe->id . ' - Matière IDs: ' . json_encode($matiereIds));
        \Log::info('Matières finales: ' . $matieres->count());
        
        // Debug dump pour voir les matières exactes
        \Log::info('Matières envoyées à la vue: ', $matieres->toArray());
        
        // Temporaire : forcer le dump pour voir ce qui est envoyé
        if (request()->has('debug')) {
            dd([
                'enseignant_id' => $enseignant->id,
                'classe_id' => $classe->id,
                'matiere_ids' => $matiereIds,
                'matieres' => $matieres,
                'matieres_count' => $matieres->count()
            ]);
        }
            
        $enseignants = collect([$enseignant])->map(function($enseignant) use ($classe) {
            $enseignant->nom_complet = $enseignant->utilisateur->nom . ' ' . $enseignant->utilisateur->prenom;
            $enseignant->matieres_classe = $enseignant->emploisTemps
                ->where('classe_id', $classe->id)
                ->where('actif', true)
                ->pluck('matiere_id')
                ->unique()
                ->toArray();
            return $enseignant;
        });
        
        $notesMensuellesCarte = [];
        $anneeDebutNotesMensuelles = null;
        if ($anneeScolaireActive && !$classe->isPrimaire()) {
            $notesMensuellesCarte = TestMensuel::carteNotesMensuellesPourClasse((int) $classe->id, $anneeScolaireActive);
            $anneeDebutNotesMensuelles = (int) optional($anneeScolaireActive->date_debut)->year;
        }

        return view('notes.teacher-saisir', compact(
            'classe',
            'matieres',
            'enseignants',
            'notesMensuellesCarte',
            'anneeDebutNotesMensuelles'
        ));
    }

    /**
     * Valider les doublons de notes pour éviter les répétitions
     * 
     * @param array $notes Les notes à valider
     * @param bool $isPrimaire Si la classe est au niveau primaire
     * @return true|string Retourne true si valide, sinon message d'erreur
     */
    private function validerDoublonsNotes($notes, $isPrimaire)
    {
        // Vérifier chaque note individuellement sans regroupement
        foreach ($notes as $noteData) {
            // Ignorer les lignes vides
            if (empty($noteData['matiere_id']) || empty($noteData['eleve_id'])) {
                continue;
            }
            
            // Ignorer si aucune note n'est saisie
            $hasNoteCours = isset($noteData['note_cours']) && $noteData['note_cours'] !== null && $noteData['note_cours'] !== '';
            $hasNoteComposition = isset($noteData['note_composition']) && $noteData['note_composition'] !== null && $noteData['note_composition'] !== '';
            
            if (!$hasNoteCours && !$hasNoteComposition) {
                continue;
            }
            
            $eleve = \App\Models\Eleve::find($noteData['eleve_id']);
            $matiere = \App\Models\Matiere::find($noteData['matiere_id']);
            
            if (!$eleve || !$matiere) {
                continue;
            }
            
            // Vérifier les notes existantes dans la base de données
            $notesExistantes = Note::where('eleve_id', $noteData['eleve_id'])
                ->where('matiere_id', $noteData['matiere_id'])
                ->where('periode', $noteData['periode'] ?? 'trimestre1')
                ->get();
            
            // Log de débogage
            \Log::info('Vérification doublons - Élève: ' . $noteData['eleve_id'] . 
                      ' - Matière: ' . $noteData['matiere_id'] . 
                      ' - Période: ' . ($noteData['periode'] ?? 'trimestre1') . 
                      ' - Notes existantes: ' . $notesExistantes->count());
            
            // Si l'élève a déjà des notes dans cette matière pour cette période, bloquer
            if ($notesExistantes->isNotEmpty()) {
                \Log::info('Doublon détecté pour élève ' . $noteData['eleve_id'] . ' matière ' . $noteData['matiere_id']);
                return "les notes de cette matier a été déjà enregistrée rendez vous a la direction pour une modification";
            }
        }
        
        return true;
    }

    /**
     * Valider les doublons de notes pour éviter les répétitions (pour mise à jour)
     * 
     * @param Request $request La requête de mise à jour
     * @param Note $note La note actuelle à modifier
     * @param bool $isPrimaire Si la classe est au niveau primaire
     * @return true|string Retourne true si valide, sinon message d'erreur
     */
    private function validerDoublonsNotesUpdate($request, $note, $isPrimaire)
    {
        $eleve = $note->eleve;
        $matiere = $note->matiere;
        $eleveNom = $eleve->utilisateur->prenom . ' ' . $eleve->utilisateur->nom;
        $periode = $request->periode ?? $note->periode;
        
        // Vérifier les notes existantes dans la base de données (sauf la note actuelle)
        $notesExistantes = Note::where('eleve_id', $note->eleve_id)
            ->where('matiere_id', $note->matiere_id)
            ->where('periode', $periode)
            ->where('id', '!=', $note->id)
            ->get();
        
        foreach ($notesExistantes as $noteExistente) {
            // Pour le primaire : seulement une note de composition par matière
            if ($isPrimaire) {
                if (isset($request->note_composition) && $request->note_composition !== null && $request->note_composition !== '' && $noteExistente->note_composition !== null) {
                    return "⚠️ Erreur : L'élève {$eleveNom} a déjà une note de composition pour la matière {$matiere->nom} en {$periode}. Un élève ne peut avoir qu'une seule note de composition par matière au primaire.";
                }
            } 
            // Pour le collège/lycée : une note de cours et une note de composition par matière
            else {
                if (isset($request->note_cours) && $request->note_cours !== null && $request->note_cours !== '' && $noteExistente->note_cours !== null) {
                    return "⚠️ Erreur : L'élève {$eleveNom} a déjà une note de cours pour la matière {$matiere->nom} en {$periode}. Un élève ne peut avoir qu'une seule note de cours par matière au collège/lycée.";
                }
                if (isset($request->note_composition) && $request->note_composition !== null && $request->note_composition !== '' && $noteExistente->note_composition !== null) {
                    return "⚠️ Erreur : L'élève {$eleveNom} a déjà une note de composition pour la matière {$matiere->nom} en {$periode}. Un élève ne peut avoir qu'une seule note de composition par matière au collège/lycée.";
                }
            }
        }
        
        return true;
    }

    /**
     * Enregistrer les notes saisies
     */
    public function store(Request $request)
    {
        $request->validate([
            'classe_id' => 'required|exists:classes,id',
            'notes' => 'required|array',
            'notes.*.eleve_id' => 'required|exists:eleves,id',
            'notes.*.matiere_id' => 'required|exists:matieres,id',
            'notes.*.enseignant_id' => 'required|exists:enseignants,id',
            'notes.*.note_cours' => 'nullable|numeric|min:0|max:20',
            'notes.*.note_composition' => 'nullable|numeric|min:0|max:20',
            'notes.*.coefficient' => 'required|numeric|min:1|max:10',
            'notes.*.type_evaluation' => 'required|in:devoir,controle,examen,oral,tp',
            'notes.*.periode' => 'required|in:trimestre1,trimestre2,trimestre3',
        ]);

        $matieresAvecNotes = collect();
        
        // Récupérer la classe pour déterminer le niveau
        $classe = \App\Models\Classe::findOrFail($request->classe_id);
        $isPrimaire = $classe->isPrimaire();
        $noteMax = $isPrimaire ? 10 : 20;
        $niveauTexte = $isPrimaire ? 'primaire/préscolaire' : 'collège/lycée';
        
        // Validation supplémentaire selon le niveau
        foreach ($request->notes as $index => $noteData) {
            if (isset($noteData['note_cours']) && $noteData['note_cours'] !== null && $noteData['note_cours'] > $noteMax) {
                return redirect()->back()
                    ->with('error', "⚠️ Erreur : Une note de cours supérieure à {$noteMax} a été détectée. La note maximale pour le {$niveauTexte} est {$noteMax}.")
                    ->withInput();
            }
            if (isset($noteData['note_composition']) && $noteData['note_composition'] !== null && $noteData['note_composition'] > $noteMax) {
                return redirect()->back()
                    ->with('error', "⚠️ Erreur : Une note de composition supérieure à {$noteMax} a été détectée. La note maximale pour le {$niveauTexte} est {$noteMax}.")
                    ->withInput();
            }
        }
        
        // Validation pour éviter les doublons de notes
        $validationDoublons = $this->validerDoublonsNotes($request->notes, $isPrimaire);
        if ($validationDoublons !== true) {
            // Log de débogage
            \Log::info('Validation doublons bloquée - User: ' . auth()->user()->email . ' - Erreur: ' . $validationDoublons);
            \Log::info('Notes reçues: ', $request->notes);
            
            return redirect()->back()
                ->with('error', 'les notes de cette matier a été déjà enregistrée rendez vous a la direction pour une modification')
                ->withInput();
        }
        
        DB::transaction(function() use ($request, &$matieresAvecNotes, $isPrimaire) {
            $classeId = $request->classe_id;
            
            foreach ($request->notes as $noteData) {
                // Vérifier qu'une matière et un coefficient sont sélectionnés
                if (!empty($noteData['matiere_id']) && !empty($noteData['coefficient'])) {
                    // Créer l'emploi du temps si nécessaire pour assurer que la matière apparaît dans le tableau complet
                    $emploiExistant = \App\Models\EmploiTemps::where('classe_id', $classeId)
                        ->where('matiere_id', $noteData['matiere_id'])
                        ->first();
                    
                    if (!$emploiExistant) {
                        \App\Models\EmploiTemps::create([
                            'classe_id' => $classeId,
                            'matiere_id' => $noteData['matiere_id'],
                            'enseignant_id' => $noteData['enseignant_id'],
                            'jour_semaine' => 'lundi',
                            'heure_debut' => '08:00:00',
                            'heure_fin' => '09:00:00',
                            'salle' => 'Salle 1',
                            'date_debut' => now()->startOfYear(),
                            'date_fin' => now()->endOfYear(),
                            'actif' => true
                        ]);
                    }
                    
                    // Vérifier si l'élève a déjà une note dans cette matière pour cette période
                    $noteExistante = Note::where('eleve_id', $noteData['eleve_id'])
                        ->where('matiere_id', $noteData['matiere_id'])
                        ->where('periode', $noteData['periode'])
                        ->first();
                    
                    // Si l'élève a déjà une note, passer au suivant
                    if ($noteExistante) {
                        continue;
                    }
                    
                    // Vérifier si c'est une saisie individuelle ou de groupe
                    $isIndividualSaisie = isset($noteData['note_cours']) || isset($noteData['note_composition']);
                    
                    // Si ce n'est pas une saisie individuelle et que l'élève n'a pas de note, créer une note par défaut 00
                    if (!$isIndividualSaisie) {
                        $matiere = \App\Models\Matiere::find($noteData['matiere_id']);
                        
                        // Pour le primaire : vérifier que le coefficient n'est pas 2 ou plus
                        if ($isPrimaire && $matiere && $matiere->coefficient >= 2) {
                            // Ne pas créer de note 00 pour les matières à coefficient élevé au primaire
                            continue;
                        }
                        
                        // Créer une note par défaut 00
                        $noteCours = $isPrimaire ? null : 0.00;
                        $noteComposition = 0.00;
                        
                        // Calculer la note finale
                        if ($isPrimaire) {
                            $noteFinale = $noteComposition;
                        } else {
                            $noteFinale = ($noteCours + ($noteComposition * 2)) / 3;
                        }
                        
                        // Créer la note par défaut
                        Note::create([
                            'eleve_id' => $noteData['eleve_id'],
                            'matiere_id' => $noteData['matiere_id'],
                            'enseignant_id' => $noteData['enseignant_id'] ?? auth()->user()->enseignant->id,
                            'note_cours' => $noteCours,
                            'note_composition' => $noteComposition,
                            'note_finale' => $noteFinale,
                            'note_sur' => $noteFinale ?? 20,
                            'type_evaluation' => $noteData['type_evaluation'] ?? 'devoir',
                            'titre' => $noteData['titre'] ?? 'Note par défaut',
                            'commentaire' => $noteData['commentaire'] ?? '',
                            'date_evaluation' => $noteData['date_evaluation'] ?? now()->format('Y-m-d'),
                            'periode' => $noteData['periode'],
                            'coefficient' => $noteData['coefficient'] ?? 1,
                        ]);
                        
                        continue; // Passer à l'élève suivant
                    }
                    
                    // Déterminer les notes
                    $noteCours = !empty($noteData['note_cours']) && $noteData['note_cours'] !== '' ? $noteData['note_cours'] : null;
                    $noteComposition = !empty($noteData['note_composition']) && $noteData['note_composition'] !== '' ? $noteData['note_composition'] : null;
                    
                    // Pour le primaire : ne créer une note que si une note de composition est saisie
                    if ($isPrimaire) {
                        if ($noteComposition === null) {
                            // Ne pas créer de note si aucune note de composition n'est saisie au primaire
                            continue;
                        }
                        $noteCours = null; // Forcer null pour note_cours au primaire
                    } else {
                        // Pour collège/lycée : ne créer une note que si au moins une des deux notes est saisie
                        if ($noteCours === null && $noteComposition === null) {
                            // Ne pas créer de note si aucune note n'est saisie
                            continue;
                        }
                    }
                    
                    // Calculer la note finale selon le niveau
                    if ($isPrimaire) {
                        // Pour primaire : note finale = note composition
                        $noteFinale = $noteComposition ?? null;
                    } else {
                        // Pour collège/lycée : (Note Cours + (Note Composition * 2)) / 3
                        if ($noteCours === null && $noteComposition === null) {
                            $noteFinale = null;
                        } elseif ($noteCours === null) {
                            $noteFinale = $noteComposition;
                        } elseif ($noteComposition === null) {
                            $noteFinale = $noteCours;
                        } else {
                            $noteFinale = ($noteCours + ($noteComposition * 2)) / 3;
                        }
                    }
                    
                    // Créer la note avec les nouveaux champs
                    Note::create([
                        'eleve_id' => $noteData['eleve_id'],
                        'matiere_id' => $noteData['matiere_id'],
                        'enseignant_id' => $noteData['enseignant_id'],
                        'note_cours' => $noteCours,
                        'note_composition' => $noteComposition,
                        'note_finale' => $noteFinale,
                        'note_sur' => $noteFinale,
                        'type_evaluation' => $noteData['type_evaluation'],
                        'titre' => $noteData['titre'] ?? null,
                        'commentaire' => $noteData['commentaire'] ?? null,
                        'date_evaluation' => $noteData['date_evaluation'] ?? now(),
                        'periode' => $noteData['periode'],
                        'coefficient' => $noteData['coefficient'],
                    ]);
                    
                    $matieresAvecNotes->push($noteData['matiere_id']);
                }
            }
        });

        $matieresUniques = $matieresAvecNotes->unique();
        
        if ($matieresUniques->count() > 0) {
            $message = 'Notes enregistrées avec succès';
            $nomsMatieres = $matieresUniques->map(function($matiereId) {
                return \App\Models\Matiere::find($matiereId)->nom ?? 'Matière inconnue';
            })->implode(', ');
            
            $message .= '. Les colonnes pour les matières suivantes ont été automatiquement créées dans le tableau complet : ' . $nomsMatieres;
            $message .= '. Note : Les élèves sans notes saisies ont reçu une note par défaut de 0.00.';
            
            return redirect()->back()->with('success', $message);
        } else {
            return redirect()->back()->with('error', 'les notes de cette matier a été déjà enregistrée rendez vous a la direction pour une modification');
        }
    }

    /**
     * Afficher les notes d'un élève (vue interactive)
     */
    public function eleveNotes(Request $request, $eleveId)
    {
        $periode = $request->input('periode', 'trimestre1');
        $eleve = Eleve::with(['utilisateur', 'classe'])->findOrFail($eleveId);
        
        // Récupérer les notes de l'élève pour la période
        $notes = Note::where('eleve_id', $eleveId)
            ->where('periode', $periode)
            ->with(['matiere', 'enseignant'])
            ->get()
            ->groupBy('matiere_id');

        // Calculer les moyennes par matière
        $moyennesParMatiere = [];

        foreach ($notes as $matiereId => $notesMatiere) {
            $matiere = $notesMatiere->first()->matiere;
            $coefMatiereDefaut = $matiere ? ($matiere->coefficient ?? 1) : 1;

            // Moyenne pondérée par le coefficient de chaque note (modifiable)
            $sommeNoteCoeff = 0;
            $sommeCoeff = 0;

            foreach ($notesMatiere as $note) {
                $noteFinale = $note->note_finale ?? $note->calculerNoteFinale();
                if ($noteFinale === null) {
                    continue;
                }
                $coefNote = $note->coefficient ?? $coefMatiereDefaut;
                if ($coefNote <= 0) {
                    $coefNote = $coefMatiereDefaut;
                }
                $sommeNoteCoeff += $noteFinale * $coefNote;
                $sommeCoeff += $coefNote;
            }

            if ($sommeCoeff <= 0) {
                continue;
            }

            $moyenneMatiere = $sommeNoteCoeff / $sommeCoeff;
            $coefficientMatiere = $sommeCoeff; // Coefficient effectif = somme des coef des notes
            $points = $moyenneMatiere * $coefficientMatiere;

            $moyennesParMatiere[$matiereId] = [
                'matiere' => $matiere,
                'notes' => $notesMatiere,
                'moyenne' => $moyenneMatiere,
                'coefficient' => $coefficientMatiere,
                'points' => $points
            ];
        }

        // Moyenne générale : même calcul que le classement / statistiques (arrondi 2 déc.)
        $moyenneGenerale = Note::calculerMoyenneGenerale($eleveId, $periode);

        // Calculer l'appréciation générale
        $appreciationGenerale = $eleve->classe->getAppreciation($moyenneGenerale);

        // Calculer le rang dans la classe
        $anneeRang = $eleve->annee_scolaire_id ?? \App\Models\AnneeScolaire::anneeActive()?->id;
        $rang = $this->calculerRangPourListeResultat($eleve->id, $eleve->classe_id, $periode, $anneeRang);

        return view('notes.eleve', compact(
            'eleve', 
            'periode', 
            'moyennesParMatiere', 
            'moyenneGenerale', 
            'appreciationGenerale',
            'rang'
        ));
    }

    /**
     * Afficher le bulletin de notes d'un élève
     */
    public function bulletin(Request $request, $eleveId, $periode = 'trimestre1')
    {
        $periode = $request->input('periode', $periode);
        $eleve = Eleve::with(['utilisateur', 'classe'])->findOrFail($eleveId);
        
        // Partager les couleurs avec la vue
        View::share('couleurs', [
            'general' => \App\Models\CouleurParametre::getCouleursParCategorie('general'),
            'bulletin' => \App\Models\CouleurParametre::getCouleursParCategorie('bulletin'),
            'resultat' => \App\Models\CouleurParametre::getCouleursParCategorie('resultat'),
            'document' => \App\Models\CouleurParametre::getCouleursParCategorie('document'),
        ]);
        
        // Récupérer les notes de l'élève pour la période
        $notes = Note::where('eleve_id', $eleveId)
            ->where('periode', $periode)
            ->with(['matiere', 'enseignant'])
            ->get()
            ->groupBy('matiere_id');

        // Calculer les moyennes par matière
        $moyennesParMatiere = [];

        foreach ($notes as $matiereId => $notesMatiere) {
            $matiere = $notesMatiere->first()->matiere;
            $coefMatiereDefaut = $matiere ? ($matiere->coefficient ?? 1) : 1;

            $sommeNoteCoeff = 0;
            $sommeCoeff = 0;
            foreach ($notesMatiere as $note) {
                $noteFinale = $note->note_finale ?? $note->calculerNoteFinale();
                if ($noteFinale === null) continue;
                $coefNote = $note->coefficient ?? $coefMatiereDefaut;
                if ($coefNote <= 0) $coefNote = $coefMatiereDefaut;
                $sommeNoteCoeff += $noteFinale * $coefNote;
                $sommeCoeff += $coefNote;
            }
            if ($sommeCoeff <= 0) continue;

            $moyenneMatiere = $sommeNoteCoeff / $sommeCoeff;
            $coefficientMatiere = $sommeCoeff;
            $points = $moyenneMatiere * $coefficientMatiere;

            $moyennesParMatiere[$matiereId] = [
                'matiere' => $matiere,
                'notes' => $notesMatiere,
                'moyenne' => $moyenneMatiere,
                'coefficient' => $coefficientMatiere,
                'points' => $points
            ];
        }

        // Moyenne générale : identique au classement / statistiques
        $moyenneGenerale = Note::calculerMoyenneGenerale($eleveId, $periode);
        $appreciationGenerale = $eleve->classe->getAppreciation($moyenneGenerale);
        $anneeRang = $eleve->annee_scolaire_id ?? \App\Models\AnneeScolaire::anneeActive()?->id;
        $rang = $this->calculerRangPourListeResultat($eleve->id, $eleve->classe_id, $periode, $anneeRang);

        return view('notes.bulletin', compact(
            'eleve', 
            'periode', 
            'moyennesParMatiere', 
            'moyenneGenerale', 
            'appreciationGenerale',
            'rang'
        ));
    }

    /**
     * Rang dans la classe pour un trimestre donné, aligné sur la fiche statistiques / classement :
     * même périmètre (classe + année scolaire) et même moyenne que Note::calculerMoyenneGenerale(..., $periode).
     * En cas d'égalité de moyenne, ordre stable par id élève (comme un second critère de tri).
     */
    private function calculerRangPourListeResultat(int $eleveId, int $classeId, string $periode, ?int $anneeScolaireId): int
    {
        $query = Eleve::where('classe_id', $classeId);
        if ($anneeScolaireId) {
            $query->where('annee_scolaire_id', $anneeScolaireId);
        }
        $eleves = $query->orderBy('id')->get();

        $lignes = [];
        foreach ($eleves as $e) {
            $lignes[] = [
                'id' => $e->id,
                'moyenne' => Note::calculerMoyenneGenerale($e->id, $periode),
            ];
        }

        usort($lignes, function (array $a, array $b) {
            $cmp = $b['moyenne'] <=> $a['moyenne'];
            if ($cmp !== 0) {
                return $cmp;
            }
            return $a['id'] <=> $b['id'];
        });

        foreach ($lignes as $index => $ligne) {
            if ((int) $ligne['id'] === (int) $eleveId) {
                return $index + 1;
            }
        }

        return max(1, count($lignes));
    }

    /**
     * Récupérer le coefficient d'une matière (API)
     */
    public function getCoefficientMatiere($matiereId)
    {
        $matiere = Matiere::findOrFail($matiereId);
        return response()->json(['coefficient' => $matiere->coefficient]);
    }

    /**
     * Afficher le formulaire de sélection de classe pour les bulletins
     */
    public function bulletins()
    {
        // Récupérer l'année scolaire active
        $anneeScolaireActive = \App\Models\AnneeScolaire::anneeActive();
        
        if (!$anneeScolaireActive) {
            return redirect()->back()->with('error', 'Aucune année scolaire active trouvée. Veuillez activer une année scolaire.');
        }
        
        // Filtrer les classes du cycle de l'utilisateur, avec des élèves de l'année scolaire active
        $classes = Classe::query()
            ->visiblesPourUtilisateur()
            ->whereHas('eleves', function($query) use ($anneeScolaireActive) {
                $query->where('annee_scolaire_id', $anneeScolaireActive->id);
            })->with(['eleves' => function($query) use ($anneeScolaireActive) {
                $query->where('annee_scolaire_id', $anneeScolaireActive->id);
            }])->orderBy('niveau')->orderBy('nom')->get();
        
        return view('notes.bulletins', compact('classes', 'anneeScolaireActive'));
    }

    /**
     * Générer les bulletins de notes pour une classe
     */
    public function genererBulletins(Request $request, $classeId)
    {
        // Récupérer l'année scolaire active
        $anneeScolaireActive = \App\Models\AnneeScolaire::anneeActive();
        
        // Partager les couleurs avec la vue
        View::share('couleurs', [
            'general' => \App\Models\CouleurParametre::getCouleursParCategorie('general'),
            'bulletin' => \App\Models\CouleurParametre::getCouleursParCategorie('bulletin'),
            'resultat' => \App\Models\CouleurParametre::getCouleursParCategorie('resultat'),
            'document' => \App\Models\CouleurParametre::getCouleursParCategorie('document'),
        ]);
        
        if (!$anneeScolaireActive) {
            return redirect()->back()->with('error', 'Aucune année scolaire active trouvée. Veuillez activer une année scolaire.');
        }
        
        $periode = $request->input('periode', 'trimestre1');
        $eleveId = $request->input('eleve'); // Récupérer l'ID de l'élève si spécifié
        
        $classe = Classe::findOrFail($classeId);

        $elevesClasse = Eleve::where('classe_id', $classeId)
            ->where('annee_scolaire_id', $anneeScolaireActive->id)
            ->with('utilisateur')
            ->orderBy('id')
            ->get();

        $elevesActifs = $elevesClasse;
        
        // Si un élève spécifique est demandé, filtrer pour ne garder que cet élève
        if ($eleveId) {
            $elevesActifs = $elevesActifs->filter(function($eleve) use ($eleveId) {
                return $eleve->id == $eleveId;
            })->values();
        }

        $classe->setRelation('eleves', $elevesActifs);
        $cache = $this->preparerCacheBulletinsTrimestrielsClasse($elevesClasse, $periode);
        
        // Logique de génération des bulletins
        $bulletins = [];
        foreach ($elevesActifs as $eleve) {
            $notesDetaillees = $cache['notesDetailleesParEleve'][$eleve->id] ?? [];
            $moyenneGenerale = $cache['moyennesParEleve'][$eleve->id] ?? 0;
            $rang = $cache['rangs'][$eleve->id] ?? 1;
            
            // Générer un hash unique pour sécuriser le bulletin
            // Le hash est basé sur les données du bulletin + la clé secrète de l'application
            $dataToHash = $eleve->id . '|' . $classeId . '|' . $periode . '|' . $anneeScolaireActive->id . '|' . number_format($moyenneGenerale, 2);
            $verificationHash = hash_hmac('sha256', $dataToHash, config('app.key'));
            
            // Créer le token de vérification (format base64 encodé)
            $token = base64_encode(json_encode([
                'e' => $eleve->id,
                'c' => $classeId,
                'p' => $periode,
                'a' => $anneeScolaireActive->id,
                'h' => $verificationHash
            ]));
            
            // URL de vérification pour le QR code
            $verificationUrl = url('/notes/bulletin/verifier/' . $token);
            
            $bulletins[] = [
                'eleve' => $eleve,
                'notes' => $notesDetaillees,
                'moyenne_generale' => $moyenneGenerale,
                'rang' => $rang,
                'verification_token' => $token,
                'verification_url' => $verificationUrl
            ];
        }
        
        // Trier les bulletins par ordre de mérite (par rang, puis par moyenne générale)
        usort($bulletins, function($a, $b) {
            // D'abord par rang (1er avant 2ème)
            if ($a['rang'] != $b['rang']) {
                return $a['rang'] <=> $b['rang'];
            }
            // En cas d'égalité de rang, trier par moyenne générale décroissante
            return $b['moyenne_generale'] <=> $a['moyenne_generale'];
        });
        
        return view('notes.bulletins-classe', compact('classe', 'bulletins', 'periode', 'anneeScolaireActive'));
    }

    /**
     * Télécharger les bulletins de la classe en PDF (même format et design qu'à l'écran)
     */
    public function bulletinsClassePdf(Request $request, $classeId)
    {
        set_time_limit(180);

        // Partager les couleurs avec la vue
        View::share('couleurs', [
            'general' => \App\Models\CouleurParametre::getCouleursParCategorie('general'),
            'bulletin' => \App\Models\CouleurParametre::getCouleursParCategorie('bulletin'),
            'resultat' => \App\Models\CouleurParametre::getCouleursParCategorie('resultat'),
            'document' => \App\Models\CouleurParametre::getCouleursParCategorie('document'),
        ]);

        $anneeScolaireActive = \App\Models\AnneeScolaire::anneeActive();
        if (!$anneeScolaireActive) {
            return redirect()->back()->with('error', 'Aucune année scolaire active trouvée.');
        }
        
        $periode = $request->input('periode', 'trimestre1');
        $eleveId = $request->input('eleve'); // Récupérer l'ID de l'élève si spécifié
        
        $classe = Classe::findOrFail($classeId);

        $elevesClasse = Eleve::where('classe_id', $classeId)
            ->where('annee_scolaire_id', $anneeScolaireActive->id)
            ->with('utilisateur')
            ->orderBy('id')
            ->get();

        $elevesActifs = $elevesClasse;
        
        // Si un élève spécifique est demandé, filtrer pour ne garder que cet élève
        if ($eleveId) {
            $elevesActifs = $elevesActifs->filter(function($eleve) use ($eleveId) {
                return $eleve->id == $eleveId;
            })->values();
        }

        $cache = $this->preparerCacheBulletinsTrimestrielsClasse($elevesClasse, $periode);
        
        $bulletins = [];
        foreach ($elevesActifs as $eleve) {
            $notesDetaillees = $cache['notesDetailleesParEleve'][$eleve->id] ?? [];
            $moyenneGenerale = $cache['moyennesParEleve'][$eleve->id] ?? 0;
            $rang = $cache['rangs'][$eleve->id] ?? 1;
            $dataToHash = $eleve->id . '|' . $classeId . '|' . $periode . '|' . $anneeScolaireActive->id . '|' . number_format($moyenneGenerale, 2);
            $verificationHash = hash_hmac('sha256', $dataToHash, config('app.key'));
            $token = base64_encode(json_encode([
                'e' => $eleve->id,
                'c' => $classeId,
                'p' => $periode,
                'a' => $anneeScolaireActive->id,
                'h' => $verificationHash
            ]));
            $verificationUrl = url('/notes/bulletin/verifier/' . $token);
            $bulletins[] = [
                'eleve' => $eleve,
                'notes' => $notesDetaillees,
                'moyenne_generale' => $moyenneGenerale,
                'rang' => $rang,
                'verification_token' => $token,
                'verification_url' => $verificationUrl
            ];
        }
        usort($bulletins, function($a, $b) {
            if ($a['rang'] != $b['rang']) return $a['rang'] <=> $b['rang'];
            return $b['moyenne_generale'] <=> $a['moyenne_generale'];
        });

        $schoolInfo = \App\Helpers\SchoolHelper::getSchoolInfo();
        $logoDataUri = null;
        if ($schoolInfo && !empty($schoolInfo->logo)) {
            $logoPath = storage_path('app/public/' . $schoolInfo->logo);
            if (is_file($logoPath)) {
                $finfo = finfo_open(FILEINFO_MIME_TYPE);
                $mime = finfo_file($finfo, $logoPath) ?: 'image/png';
                finfo_close($finfo);
                $logoDataUri = 'data:' . $mime . ';base64,' . base64_encode(file_get_contents($logoPath));
            }
        }

        $pdf = Pdf::loadView('notes.bulletins-classe-pdf', compact('classe', 'bulletins', 'periode', 'anneeScolaireActive', 'logoDataUri'));
        $pdf->setPaper('A4', 'portrait');
        $pdf->setOption('enable-local-file-access', true);
        $pdf->setOption('isHtml5ParserEnabled', true);
        $pdf->setOption('isRemoteEnabled', false);
        $pdf->setOption('defaultFont', 'DejaVu Sans');
        $fileName = 'bulletins-' . \Str::slug($classe->nom) . '-' . $periode . '-' . now()->format('Y-m-d') . '.pdf';
        return $pdf->download($fileName);
    }

    /**
     * Rapport global des notes
     */
    public function rapportGlobal()
    {
        // Récupérer l'année scolaire active
        $anneeScolaireActive = \App\Models\AnneeScolaire::anneeActive();
        
        if (!$anneeScolaireActive) {
            return redirect()->back()->with('error', 'Aucune année scolaire active trouvée. Veuillez activer une année scolaire.');
        }
        
        $user = auth()->user();
        
        if ($user->isAdmin()) {
            $classes = Classe::actif()->visiblesPourUtilisateur()
                ->whereHas('eleves', function($query) use ($anneeScolaireActive) {
                    $query->where('annee_scolaire_id', $anneeScolaireActive->id);
                })
                ->with(['eleves' => function($query) use ($anneeScolaireActive) {
                    $query->where('annee_scolaire_id', $anneeScolaireActive->id);
                }, 'eleves.notes'])
                ->get();
        } else {
            $enseignant = $user->enseignant;
            $classes = Classe::actif()->visiblesPourUtilisateur()
                ->whereHas('emploisTemps', function($query) use ($enseignant) {
                    $query->where('enseignant_id', $enseignant->id)->actif()->pourAnneeActive();
                })
                ->whereHas('eleves', function($query) use ($anneeScolaireActive) {
                    $query->where('annee_scolaire_id', $anneeScolaireActive->id);
                })
                ->with(['eleves' => function($query) use ($anneeScolaireActive) {
                    $query->where('annee_scolaire_id', $anneeScolaireActive->id);
                }, 'eleves.notes'])
                ->get();
        }

        // Filtrer les notes par élèves de l'année scolaire active
        $elevesIds = \App\Models\Eleve::where('annee_scolaire_id', $anneeScolaireActive->id)->pluck('id');
        
        $statistiques = [
            'total_notes' => Note::whereIn('eleve_id', $elevesIds)->count(),
            'moyenne_generale' => Note::whereIn('eleve_id', $elevesIds)->whereNotNull('note_finale')->avg('note_finale'),
            'notes_ce_mois' => Note::whereIn('eleve_id', $elevesIds)->whereMonth('created_at', now()->month)->count(),
            'classes_actives' => $classes->count()
        ];

        return view('notes.rapport-global', compact('classes', 'statistiques', 'anneeScolaireActive'));
    }

    /**
     * Exporter les notes au format CSV
     */
    public function exporterNotes(Request $request)
    {
        $classeId = $request->get('classe_id');
        $periode = $request->get('periode');
        
        $query = Note::with(['eleve.utilisateur', 'matiere', 'enseignant.utilisateur']);
        
        if ($classeId) {
            $query->whereHas('eleve', function($q) use ($classeId) {
                $q->where('classe_id', $classeId);
            });
        }
        
        if ($periode) {
            $query->where('periode', $periode);
        }
        
        $notes = $query->get();
        
        $filename = 'notes_export_' . date('Y-m-d_H-i-s') . '.csv';
        
        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
            'Pragma' => 'no-cache',
            'Expires' => '0'
        ];
        
        $callback = function() use ($notes) {
            $file = fopen('php://output', 'w');
            
            // Ajouter le BOM UTF-8 pour Excel
            fprintf($file, chr(0xEF).chr(0xBB).chr(0xBF));
            
            // En-têtes CSV
            fputcsv($file, [
                'Élève',
                'Classe', 
                'Matière',
                'Note Finale',
                'Note Cours',
                'Note Composition',
                'Coefficient',
                'Type Évaluation',
                'Période',
                'Date Évaluation',
                'Enseignant',
                'Commentaire'
            ]);
            
            // Données
            foreach ($notes as $note) {
                fputcsv($file, [
                    $note->eleve->nom_complet ?? 'N/A',
                    $note->eleve->classe->nom ?? 'N/A',
                    $note->matiere->nom ?? 'N/A',
                    $note->note_finale ?? 'N/A',
                    $note->note_cours ?? 'N/A',
                    $note->note_composition ?? 'N/A',
                    $note->coefficient ?? 1,
                    $note->type_evaluation ?? 'N/A',
                    $note->periode ?? 'N/A',
                    $note->date_evaluation ? $note->date_evaluation->format('d/m/Y') : 'N/A',
                    $note->enseignant->nom_complet ?? 'N/A',
                    $note->commentaire ?? ''
                ]);
            }
            
            fclose($file);
        };
        
        return response()->stream($callback, 200, $headers);
    }

    /**
     * Paramètres de notation
     */
    public function parametres()
    {
        $periodesScolaires = \App\Models\PeriodeScolaire::ordered()->get();
        $periodesJson = $periodesScolaires->mapWithKeys(function ($periode) {
            return [
                $periode->id => [
                    'id' => $periode->id,
                    'nom' => $periode->nom,
                    'date_debut' => $periode->date_debut->format('Y-m-d'),
                    'date_fin' => $periode->date_fin->format('Y-m-d'),
                    'date_conseil' => $periode->date_conseil->format('Y-m-d'),
                    'couleur' => $periode->couleur,
                    'actif' => (bool) $periode->actif,
                    'ordre' => $periode->ordre,
                ],
            ];
        });

        return view('notes.parametres', compact('periodesScolaires', 'periodesJson'));
    }

    /**
     * Règles de validation communes pour les périodes scolaires.
     */
    private function validatePeriodeScolaireRequest(Request $request): array
    {
        $validated = $request->validate([
            'nom' => 'required|string|max:255',
            'date_debut' => 'required|date',
            'date_fin' => 'required|date|after_or_equal:date_debut',
            'date_conseil' => 'required|date|after_or_equal:date_fin',
            'couleur' => 'required|string|in:primary,success,warning,danger,info,secondary',
            'ordre' => 'required|integer|min:1|max:10',
        ]);

        $validated['actif'] = $request->boolean('actif');

        return $validated;
    }

    /**
     * Récupérer les notes détaillées d'un élève par matière
     */
    private function getNotesDetailleesElevePeriode($eleveId, $periode)
    {
        $notes = Note::where('eleve_id', $eleveId)
            ->where('periode', $periode)
            ->with('matiere')
            ->get();

        return $this->construireNotesDetailleesDepuisCollection($notes);
    }

    /**
     * Construire le détail des notes par matière à partir d'une collection (sans requête SQL).
     */
    private function construireNotesDetailleesDepuisCollection($notes): array
    {
        $notesParMatiere = [];

        foreach (collect($notes)->groupBy('matiere_id') as $matiereId => $notesMatiere) {
            $matiere = $notesMatiere->first()->matiere;
            $coefMatiereDefaut = $matiere ? ($matiere->coefficient ?? 1) : 1;

            $sommeNoteCoeff = 0;
            $sommeCoeff = 0;
            $sommeNoteCours = 0;
            $nombreNotesCours = 0;
            $sommeNoteComposition = 0;
            $nombreNotesComposition = 0;

            foreach ($notesMatiere as $note) {
                $noteFinale = $note->note_finale ?? $note->calculerNoteFinale();
                if ($noteFinale === null) {
                    continue;
                }
                $coefNote = $note->coefficient ?? $coefMatiereDefaut;
                if ($coefNote <= 0) {
                    $coefNote = $coefMatiereDefaut;
                }
                $sommeNoteCoeff += $noteFinale * $coefNote;
                $sommeCoeff += $coefNote;
                if ($note->note_cours !== null) {
                    $sommeNoteCours += $note->note_cours;
                    $nombreNotesCours++;
                }
                if ($note->note_composition !== null) {
                    $sommeNoteComposition += $note->note_composition;
                    $nombreNotesComposition++;
                }
            }

            $moyenneNoteCours = $nombreNotesCours > 0 ? $sommeNoteCours / $nombreNotesCours : 0;
            $moyenneNoteComposition = $nombreNotesComposition > 0 ? $sommeNoteComposition / $nombreNotesComposition : 0;

            if ($sommeCoeff <= 0) {
                continue;
            }

            $noteFinaleMatiere = $sommeNoteCoeff / $sommeCoeff;
            $points = $noteFinaleMatiere * $sommeCoeff;

            $notesParMatiere[$matiere->nom] = [
                'matiere' => $matiere,
                'coefficient' => $sommeCoeff,
                'note_cours' => round($moyenneNoteCours, 2),
                'note_composition' => round($moyenneNoteComposition, 2),
                'note_finale' => round($noteFinaleMatiere, 2),
                'points' => round($points, 2),
            ];
        }

        return $notesParMatiere;
    }

    /**
     * Pré-calculer notes, moyennes et rangs trimestriels pour toute une classe (évite N+1).
     */
    private function preparerCacheBulletinsTrimestrielsClasse($eleves, string $periode): array
    {
        $eleveIds = $eleves->pluck('id')->all();
        $notesParEleve = [];
        $moyennesParEleve = [];
        $notesDetailleesParEleve = [];

        foreach ($eleveIds as $eleveId) {
            $notesParEleve[$eleveId] = collect();
        }

        if (!empty($eleveIds)) {
            $allNotes = Note::whereIn('eleve_id', $eleveIds)
                ->where('periode', $periode)
                ->with('matiere')
                ->get();

            foreach ($allNotes as $note) {
                $notesParEleve[$note->eleve_id]->push($note);
            }
        }

        foreach ($eleves as $eleve) {
            $notes = $notesParEleve[$eleve->id];
            $moyennesParEleve[$eleve->id] = $notes->isEmpty()
                ? 0
                : Note::calculerMoyenneGeneraleDepuisCollection($notes);
            $notesDetailleesParEleve[$eleve->id] = $this->construireNotesDetailleesDepuisCollection($notes);
        }

        $lignes = [];
        foreach ($eleves as $eleve) {
            $lignes[] = [
                'id' => $eleve->id,
                'moyenne' => $moyennesParEleve[$eleve->id] ?? 0,
            ];
        }

        return [
            'notesParEleve' => $notesParEleve,
            'moyennesParEleve' => $moyennesParEleve,
            'notesDetailleesParEleve' => $notesDetailleesParEleve,
            'rangs' => $this->assignerRangsClasse($lignes),
        ];
    }

    /**
     * Calculer la moyenne générale d'un élève
     */
    /**
     * Moyenne générale trimestrielle — délègue au modèle (référence unique : classement, bulletins, vérification QR).
     */
    private function calculerMoyenneGeneralePeriode($eleveId, $periode)
    {
        return Note::calculerMoyenneGenerale($eleveId, $periode);
    }

    private function getMoisListe(): array
    {
        return [
            1 => 'Janvier', 2 => 'Février', 3 => 'Mars', 4 => 'Avril',
            5 => 'Mai', 6 => 'Juin', 7 => 'Juillet', 8 => 'Août',
            9 => 'Septembre', 10 => 'Octobre', 11 => 'Novembre', 12 => 'Décembre',
        ];
    }

    /**
     * Résout mois/année des tests mensuels en s'alignant sur l'année scolaire active.
     */
    private function resolvePeriodeMensuelle(Request $request): array
    {
        $anneeScolaireActive = \App\Models\AnneeScolaire::anneeActive();
        $moisListe = $this->getMoisListe();

        $defaultMois = (int) now()->format('n');
        $defaultAnnee = (int) now()->format('Y');

        if ($anneeScolaireActive) {
            $debut = $anneeScolaireActive->date_debut->copy()->startOfDay();
            $fin = $anneeScolaireActive->date_fin->copy()->endOfDay();
            $reference = now()->between($debut, $fin) ? now() : $debut;
            $defaultMois = (int) $reference->format('n');
            $defaultAnnee = (int) $reference->format('Y');
        }

        $mois = (int) $request->get('mois', $defaultMois);
        $annee = (int) $request->get('annee', $defaultAnnee);

        if ($anneeScolaireActive) {
            $anneesDisponibles = range(
                (int) $anneeScolaireActive->date_debut->format('Y'),
                (int) $anneeScolaireActive->date_fin->format('Y')
            );
            if (!in_array($annee, $anneesDisponibles, true)) {
                $annee = $defaultAnnee;
            }
        } else {
            $anneesDisponibles = range((int) date('Y') - 2, (int) date('Y') + 2);
        }

        if ($mois < 1 || $mois > 12) {
            $mois = $defaultMois;
        }

        return compact('mois', 'annee', 'moisListe', 'anneesDisponibles', 'anneeScolaireActive');
    }

    /**
     * Classes visibles pour les tests mensuels (admin, personnel, enseignant).
     */
    private function classesMensuelAccessibles($anneeScolaireActive = null)
    {
        $anneeScolaireActive = $anneeScolaireActive ?: \App\Models\AnneeScolaire::anneeActive();
        if (!$anneeScolaireActive) {
            return collect();
        }

        $user = auth()->user();
        $query = Classe::actif()->visiblesPourUtilisateur()
            ->whereHas('eleves', function ($query) use ($anneeScolaireActive) {
                $query->where('annee_scolaire_id', $anneeScolaireActive->id)
                      ->where('actif', true);
            });

        if ($user->isTeacher()) {
            $enseignant = $user->enseignant;
            if (!$enseignant) {
                return collect();
            }
            $query->whereHas('emploisTemps', function ($q) use ($enseignant) {
                $q->where('enseignant_id', $enseignant->id)->actif()->pourAnneeActive();
            });
        } elseif (!($user->isAdmin() || $user->isSuperAdmin() || $user->role === 'personnel_admin')) {
            return collect();
        }

        return $query->with(['eleves' => function ($query) use ($anneeScolaireActive) {
                $query->where('annee_scolaire_id', $anneeScolaireActive->id)
                      ->where('actif', true)
                      ->with('utilisateur')
                      ->orderBy('id', 'asc');
            }])
            ->orderBy('id', 'asc')
            ->get();
    }

    /**
     * Calcule moyennes et rangs mensuels (1er, 2ème, 3ème…) pour une collection d'élèves.
     */
    private function classerResultatsMensuels($eleves, int $mois, int $annee): array
    {
        $resultats = [];
        foreach ($eleves as $eleve) {
            $moyenne = TestMensuel::calculerMoyenneMensuelle($eleve->id, $mois, $annee);
            if ($moyenne === null) {
                $moyenne = 0.00;
            }
            $resultats[] = [
                'eleve' => $eleve,
                'moyenne' => $moyenne,
            ];
        }

        usort($resultats, function ($a, $b) {
            return $b['moyenne'] <=> $a['moyenne'];
        });

        $rang = 1;
        foreach ($resultats as &$resultat) {
            $resultat['rang'] = $rang++;
        }
        unset($resultat);

        return $resultats;
    }

    /**
     * Résout et valide la sélection de classes pour la fusion (au moins 2, déjà accessibles).
     */
    private function resoudreClassesFusion(Request $request)
    {
        $classeIds = collect((array) $request->input('classes', []))
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->values();

        $redirect = redirect()->route('notes.mensuel.fusion')
            ->withInput()
            ->with('error', 'Veuillez sélectionner au moins deux classes.');

        if ($classeIds->count() < 2) {
            return [null, $redirect];
        }

        $accessibles = $this->classesMensuelAccessibles();
        $classes = $accessibles->whereIn('id', $classeIds->all())->values();

        if ($classes->count() !== $classeIds->count() || $classes->count() < 2) {
            return [null, redirect()->route('notes.mensuel.fusion')
                ->withInput()
                ->with('error', 'Une ou plusieurs classes sélectionnées ne sont pas accessibles.')];
        }

        return [$classes, null];
    }

    /**
     * Afficher les statistiques des notes par classe
     */
    public function statistiques(Request $request)
    {
        // Récupérer l'année scolaire active
        $anneeScolaireActive = \App\Models\AnneeScolaire::anneeActive();
        
        if (!$anneeScolaireActive) {
            return redirect()->back()->with('error', 'Aucune année scolaire active trouvée. Veuillez activer une année scolaire.');
        }
        
        // Filtrer les classes du cycle de l'utilisateur, avec des élèves de l'année scolaire active
        $classes = Classe::query()
            ->visiblesPourUtilisateur()
            ->whereHas('eleves', function($query) use ($anneeScolaireActive) {
                $query->where('annee_scolaire_id', $anneeScolaireActive->id);
            })->with(['eleves' => function($query) use ($anneeScolaireActive) {
                $query->where('annee_scolaire_id', $anneeScolaireActive->id);
            }])->orderBy('niveau')->orderBy('nom')->get();
        
        $classeId = $request->get('classe_id');
        $periodeId = $request->get('periode_id');
        $classeSelectionnee = $classeId ? ($classes->firstWhere('id', (int) $classeId) ?? Classe::find($classeId)) : null;
        $useSemestres = \App\Helpers\PeriodeHelper::utiliseSemestresPourListe(
            $classes,
            $classeSelectionnee instanceof Classe ? $classeSelectionnee : null,
            auth()->user()?->cycleGere()
        );
        $typePeriode = $useSemestres ? 'Semestre' : 'Trimestre';
        $periodes = $this->periodesPourTableauStatistique($anneeScolaireActive, $useSemestres);
        
        $stats = [];
        $periode = null;
        
        // Si un trimestre est sélectionné, calculer les statistiques
        if ($periodeId) {
            $periode = \App\Models\PeriodeScolaire::find($periodeId);
            
            if ($periode) {
                // Déterminer les classes à traiter
                $classesATraiter = $classes;
                if ($classeId) {
                    // Si une classe spécifique est sélectionnée, ne traiter que celle-ci
                    $classeSpecifique = Classe::find($classeId);
                    if ($classeSpecifique) {
                        auth()->user()?->abortSiHorsCycle($classeSpecifique);
                        $classesATraiter = collect([$classeSpecifique]);
                    }
                }
                
                // Calculer les statistiques pour chaque classe
                foreach ($classesATraiter as $classe) {
                    // Vider le cache pour s'assurer que les données sont à jour
                    \Cache::forget('tests_trimestriels_' . $classe->id . '_' . $periode->id);
                    \Cache::forget('eleves_classe_' . $classe->id);

                    // Récupérer les élèves de la classe pour l'année scolaire active
                    // Utiliser fresh() pour éviter le cache Eloquent
                    $eleves = $classe->eleves()
                        ->where('annee_scolaire_id', $anneeScolaireActive->id)
                        ->get()
                        ->map(function($eleve) {
                            // Recharger chaque élève depuis la base de données
                            $eleve = $eleve->fresh(['utilisateur']);
                            // Forcer le rechargement de l'utilisateur
                            if ($eleve->utilisateur) {
                                $eleve->utilisateur = $eleve->utilisateur->fresh();
                            }
                            return $eleve;
                        });

                    // Calculer les moyennes trimestrielles (codes trimestre1..3 comme dans la table notes)
                    $periodeCode = $this->resolvePeriodeCodePourNotes($periode);

                    \Log::info('Détection période', [
                        'periode_id' => $periode->id,
                        'periode_nom' => $periode->nom,
                        'periode_ordre' => $periode->ordre ?? 'N/A',
                        'periode_code' => $periodeCode
                    ]);
                    
                    $resultats = [];
                    foreach ($eleves as $eleve) {
                        // Utiliser les notes normales (comme dans statistiquesClasse) pour être cohérent
                        $moyenne = Note::calculerMoyenneGenerale($eleve->id, $periodeCode);
                        
                        // Si pas de notes normales, utiliser les tests mensuels comme fallback
                        if ($moyenne === null || $moyenne == 0) {
                            $moyenneTestMensuel = $this->calculerMoyenneTrimestrielle($eleve->id, $periode);
                            if ($moyenneTestMensuel !== null && $moyenneTestMensuel > 0) {
                                $moyenne = $moyenneTestMensuel;
                            }
                        }
                        
                        if ($moyenne === null) {
                            $moyenne = 0.00;
                        }
                        $resultats[] = [
                            'eleve' => $eleve,
                            'moyenne' => $moyenne
                        ];
                    }

                    // Calcul des statistiques
                    $effectifTotal = $eleves->count();
                    $isFilleFn = function($sexe) {
                        if (!$sexe) return false;
                        $s = strtolower(trim($sexe));
                        return in_array($s, ['f', 'fille', 'femme', 'feminin', 'féminin']);
                    };

                    $effectifFilles = $eleves->filter(function($eleve) use ($isFilleFn) {
                        return $eleve->utilisateur && $isFilleFn($eleve->utilisateur->sexe);
                    })->count();

                    $seuilReussite = $classe->seuil_reussite;

                    $nonComposeTotal = 0;
                    $nonComposeFilles = 0;
                    $moyennantTotal = 0;
                    $moyennantFilles = 0;

                    foreach ($resultats as $res) {
                        $eleve = $res['eleve'];
                        $moyenne = $res['moyenne'];
                        $isFille = $eleve->utilisateur && $isFilleFn($eleve->utilisateur->sexe);

                        $nonCompose = ($moyenne == 0);
                        if ($nonCompose) {
                            $nonComposeTotal++;
                            if ($isFille) {
                                $nonComposeFilles++;
                            }
                        }

                        $moyennant = ($moyenne >= $seuilReussite);
                        if ($moyennant) {
                            $moyennantTotal++;
                            if ($isFille) {
                                $moyennantFilles++;
                            }
                        }
                    }

                    $composesTotal = max(0, $effectifTotal - $nonComposeTotal);
                    $composesFilles = max(0, $effectifFilles - $nonComposeFilles);

                    $nonMoyennantTotal = max(0, $effectifTotal - $moyennantTotal);
                    $nonMoyennantFilles = max(0, $effectifFilles - $moyennantFilles);

                    $stats[$classe->id] = [
                        'classe' => $classe,
                        'effectifs' => [
                            'total' => $effectifTotal,
                            'filles' => $effectifFilles,
                        ],
                        'composes' => [
                            'total' => $composesTotal,
                            'filles' => $composesFilles,
                        ],
                        'non_composes' => [
                            'total' => $nonComposeTotal,
                            'filles' => $nonComposeFilles,
                        ],
                        'moyennant' => [
                            'total' => $moyennantTotal,
                            'filles' => $moyennantFilles,
                            'pct_total' => $effectifTotal > 0 ? round(($moyennantTotal / $effectifTotal) * 100, 1) : 0,
                            'pct_filles' => $effectifFilles > 0 ? round(($moyennantFilles / $effectifFilles) * 100, 1) : 0,
                        ],
                        'non_moyennant' => [
                            'total' => $nonMoyennantTotal,
                            'filles' => $nonMoyennantFilles,
                            'pct_total' => $effectifTotal > 0 ? round(($nonMoyennantTotal / $effectifTotal) * 100, 1) : 0,
                            'pct_filles' => $effectifFilles > 0 ? round(($nonMoyennantFilles / $effectifFilles) * 100, 1) : 0,
                        ],
                    ];
                }
            }
        }
        
        return view('notes.statistiques', compact('classes', 'anneeScolaireActive', 'stats', 'periodes', 'periode', 'classeId', 'periodeId', 'typePeriode'));
    }
    
    /**
     * Afficher la version imprimable des statistiques trimestrielles
     */
    public function statistiquesImprimer(Request $request)
    {
        // Récupérer l'année scolaire active
        $anneeScolaireActive = \App\Models\AnneeScolaire::anneeActive();
        
        if (!$anneeScolaireActive) {
            return redirect()->back()->with('error', 'Aucune année scolaire active trouvée. Veuillez activer une année scolaire.');
        }
        
        $classeId = $request->get('classe_id');
        $periodeId = $request->get('periode_id');
        
        if (!$classeId || !$periodeId) {
            return redirect()->route('notes.statistiques')->with('error', 'Veuillez sélectionner une classe et une période.');
        }
        
        $classe = Classe::findOrFail($classeId);
        auth()->user()?->abortSiHorsCycle($classe);
        $periode = \App\Models\PeriodeScolaire::findOrFail($periodeId);
        
        // Vider le cache pour s'assurer que les données sont à jour
        \Cache::forget('tests_trimestriels_' . $classe->id . '_' . $periode->id);
        \Cache::forget('eleves_classe_' . $classe->id);

        // Récupérer les élèves de la classe pour l'année scolaire active
        // Utiliser fresh() pour éviter le cache Eloquent
        $eleves = $classe->eleves()
            ->where('annee_scolaire_id', $anneeScolaireActive->id)
            ->get()
            ->map(function($eleve) {
                // Recharger chaque élève depuis la base de données
                $eleve = $eleve->fresh(['utilisateur']);
                // Forcer le rechargement de l'utilisateur
                if ($eleve->utilisateur) {
                    $eleve->utilisateur = $eleve->utilisateur->fresh();
                }
                return $eleve;
            });

        $periodeCode = $this->resolvePeriodeCodePourNotes($periode);

        // Log pour débogage
        \Log::info('Détection période (imprimer)', [
            'periode_id' => $periode->id,
            'periode_nom' => $periode->nom,
            'periode_ordre' => $periode->ordre ?? 'N/A',
            'periode_code' => $periodeCode
        ]);
        
        $resultats = [];
        foreach ($eleves as $eleve) {
            // Utiliser les notes normales (comme dans statistiquesClasse) pour être cohérent
            $moyenne = Note::calculerMoyenneGenerale($eleve->id, $periodeCode);
            
            // Si pas de notes normales, utiliser les tests mensuels comme fallback
            if ($moyenne === null || $moyenne == 0) {
                $moyenneTestMensuel = $this->calculerMoyenneTrimestrielle($eleve->id, $periode);
                if ($moyenneTestMensuel !== null && $moyenneTestMensuel > 0) {
                    $moyenne = $moyenneTestMensuel;
                }
            }
            
            if ($moyenne === null) {
                $moyenne = 0.00;
            }
            $resultats[] = [
                'eleve' => $eleve,
                'moyenne' => $moyenne
            ];
        }

        // Calcul des statistiques
        $effectifTotal = $eleves->count();
        $isFilleFn = function($sexe) {
            if (!$sexe) return false;
            $s = strtolower(trim($sexe));
            return in_array($s, ['f', 'fille', 'femme', 'feminin', 'féminin']);
        };

        $effectifFilles = $eleves->filter(function($eleve) use ($isFilleFn) {
            return $eleve->utilisateur && $isFilleFn($eleve->utilisateur->sexe);
        })->count();

        $seuilReussite = $classe->seuil_reussite;

        $nonComposeTotal = 0;
        $nonComposeFilles = 0;
        $moyennantTotal = 0;
        $moyennantFilles = 0;

        foreach ($resultats as $res) {
            $eleve = $res['eleve'];
            $moyenne = $res['moyenne'];
            $isFille = $eleve->utilisateur && $isFilleFn($eleve->utilisateur->sexe);

            $nonCompose = ($moyenne == 0);
            if ($nonCompose) {
                $nonComposeTotal++;
                if ($isFille) {
                    $nonComposeFilles++;
                }
            }

            $moyennant = ($moyenne >= $seuilReussite);
            if ($moyennant) {
                $moyennantTotal++;
                if ($isFille) {
                    $moyennantFilles++;
                }
            }
        }

        $composesTotal = max(0, $effectifTotal - $nonComposeTotal);
        $composesFilles = max(0, $effectifFilles - $nonComposeFilles);

        $nonMoyennantTotal = max(0, $effectifTotal - $moyennantTotal);
        $nonMoyennantFilles = max(0, $effectifFilles - $moyennantFilles);

        $stats = [
            'effectifs' => [
                'total' => $effectifTotal,
                'filles' => $effectifFilles,
            ],
            'composes' => [
                'total' => $composesTotal,
                'filles' => $composesFilles,
            ],
            'non_composes' => [
                'total' => $nonComposeTotal,
                'filles' => $nonComposeFilles,
            ],
            'moyennant' => [
                'total' => $moyennantTotal,
                'filles' => $moyennantFilles,
                'pct_total' => $effectifTotal > 0 ? round(($moyennantTotal / $effectifTotal) * 100, 1) : 0,
                'pct_filles' => $effectifFilles > 0 ? round(($moyennantFilles / $effectifFilles) * 100, 1) : 0,
            ],
            'non_moyennant' => [
                'total' => $nonMoyennantTotal,
                'filles' => $nonMoyennantFilles,
                'pct_total' => $effectifTotal > 0 ? round(($nonMoyennantTotal / $effectifTotal) * 100, 1) : 0,
                'pct_filles' => $effectifFilles > 0 ? round(($nonMoyennantFilles / $effectifFilles) * 100, 1) : 0,
            ],
        ];
        
        // Récupérer les informations de l'établissement
        $etablissement = \App\Models\Etablissement::principal();
        
        $typePeriode = \App\Helpers\PeriodeHelper::type($classe);

        return view('notes.statistiques-imprimer', compact('classe', 'stats', 'periode', 'etablissement', 'typePeriode'));
    }

    public function statistiquesClasse(Request $request, $classeId)
    {
        // Récupérer l'année scolaire active
        $anneeScolaireActive = \App\Models\AnneeScolaire::anneeActive();
        
        if (!$anneeScolaireActive) {
            return redirect()->back()->with('error', 'Aucune année scolaire active trouvée. Veuillez activer une année scolaire.');
        }
        
        $classe = Classe::findOrFail($classeId);
        auth()->user()?->abortSiHorsCycle($classe);
        $periode = $request->input('periode', 'trimestre1');
        
        // Filtrer les élèves par année scolaire active
        $eleves = Eleve::where('classe_id', $classeId)
            ->where('annee_scolaire_id', $anneeScolaireActive->id)
            ->with('utilisateur')
            ->get();
        
        $statistiques = [];

        foreach ($eleves as $eleve) {
            $moyenneGenerale = Note::calculerMoyenneGenerale($eleve->id, $periode);
            
            $statistiques[] = [
                'eleve' => $eleve,
                'moyenne' => $moyenneGenerale
            ];
        }

        // Trier par moyenne décroissante (même règle que les bulletins : ex-aequo → id élève croissant)
        usort($statistiques, function($a, $b) {
            $cmp = $b['moyenne'] <=> $a['moyenne'];
            if ($cmp !== 0) {
                return $cmp;
            }
            return $a['eleve']->id <=> $b['eleve']->id;
        });

        // Ajouter le rang
        foreach ($statistiques as $index => &$stat) {
            $stat['rang'] = $index + 1;
        }

        // Convertir en collection pour utiliser les méthodes Laravel
        $statistiques = collect($statistiques);

        return view('notes.statistiques-classe', compact('classe', 'periode', 'statistiques', 'anneeScolaireActive'));
    }

    /**
     * Afficher les statistiques des notes par classe (version imprimable)
     */
    public function statistiquesClasseImprimable(Request $request, $classeId)
    {
        $periode = $request->query('periode', 'trimestre1');
        if (!in_array($periode, ['trimestre1', 'trimestre2', 'trimestre3'], true)) {
            $periode = 'trimestre1';
        }

        // Récupérer l'année scolaire active
        $anneeScolaireActive = \App\Models\AnneeScolaire::anneeActive();
        
        if (!$anneeScolaireActive) {
            return redirect()->back()->with('error', 'Aucune année scolaire active trouvée. Veuillez activer une année scolaire.');
        }
        
        $classe = Classe::findOrFail($classeId);
        auth()->user()?->abortSiHorsCycle($classe);
        
        // Filtrer les élèves par année scolaire active
        $eleves = Eleve::where('classe_id', $classeId)
            ->where('annee_scolaire_id', $anneeScolaireActive->id)
            ->with('utilisateur')
            ->get();
        
        $statistiques = [];

        foreach ($eleves as $eleve) {
            $moyenneGenerale = Note::calculerMoyenneGenerale($eleve->id, $periode);
            
            $statistiques[] = [
                'eleve' => $eleve,
                'moyenne' => $moyenneGenerale
            ];
        }

        // Trier par moyenne décroissante (même règle que les bulletins : ex-aequo → id élève croissant)
        usort($statistiques, function($a, $b) {
            $cmp = $b['moyenne'] <=> $a['moyenne'];
            if ($cmp !== 0) {
                return $cmp;
            }
            return $a['eleve']->id <=> $b['eleve']->id;
        });

        // Ajouter le rang
        foreach ($statistiques as $index => &$stat) {
            $stat['rang'] = $index + 1;
        }

        // Convertir en collection pour utiliser les méthodes Laravel
        $statistiques = collect($statistiques);

        return view('notes.statistiques-classe-imprimable', compact('classe', 'periode', 'statistiques', 'anneeScolaireActive'));
    }

    /**
     * Afficher le formulaire d'édition d'une note
     */
    public function edit(Note $note)
    {
        $note->load(['eleve.classe', 'eleve.anneeScolaire', 'matiere', 'enseignant']);

        $suggestionsNoteCours = [];
        $annee = $note->eleve->anneeScolaire ?? \App\Models\AnneeScolaire::anneeActive();
        $classeEleve = $note->eleve->classe;
        if ($annee && $classeEleve && !$classeEleve->isPrimaire()) {
            foreach (\App\Helpers\PeriodeHelper::periodesDisponibles($classeEleve) as $code) {
                $suggestionsNoteCours[$code] = TestMensuel::detailMoyenneNoteCours(
                    (int) $note->eleve_id,
                    (int) $note->matiere_id,
                    $code,
                    $annee
                );
            }
        }

        return view('notes.edit', compact('note', 'suggestionsNoteCours'));
    }

    /**
     * Mettre à jour une note
     */
    public function update(Request $request, Note $note)
    {
        $request->validate([
            'note_cours' => 'nullable|numeric|min:0|max:20',
            'note_composition' => 'nullable|numeric|min:0|max:20',
            'coefficient' => 'required|numeric|min:0.1|max:10',
            'type_evaluation' => 'required|string|in:devoir,controle,examen,oral,tp',
            'titre' => 'nullable|string|max:255',
            'commentaire' => 'nullable|string|max:1000',
            'date_evaluation' => 'required|date',
            'periode' => 'required|string|in:trimestre1,trimestre2,trimestre3',
        ]);

        // Récupérer la classe pour déterminer le niveau
        $classe = $note->eleve->classe;
        $isPrimaire = $classe->isPrimaire();
        $noteMax = $isPrimaire ? 10 : 20;
        $niveauTexte = $isPrimaire ? 'primaire/préscolaire' : 'collège/lycée';
        
        // Validation supplémentaire selon le niveau
        if (isset($request->note_cours) && $request->note_cours !== null && $request->note_cours > $noteMax) {
            return redirect()->back()
                ->with('error', "⚠️ Erreur : La note de cours ne peut pas être supérieure à {$noteMax}. La note maximale pour le {$niveauTexte} est {$noteMax}.")
                ->withInput();
        }
        if (isset($request->note_composition) && $request->note_composition !== null && $request->note_composition > $noteMax) {
            return redirect()->back()
                ->with('error', "⚠️ Erreur : La note de composition ne peut pas être supérieure à {$noteMax}. La note maximale pour le {$niveauTexte} est {$noteMax}.")
                ->withInput();
        }
        
        // Validation pour éviter les doublons de notes
        $validationDoublons = $this->validerDoublonsNotesUpdate($request, $note, $isPrimaire);
        if ($validationDoublons !== true) {
            return redirect()->back()
                ->with('error', $validationDoublons)
                ->withInput();
        }
        
        $noteCours = !empty($request->note_cours) ? $request->note_cours : null;
        $noteComposition = !empty($request->note_composition) ? $request->note_composition : null;
        
        // Calculer la note finale selon le niveau
        if ($isPrimaire) {
            // Pour primaire : note finale = note composition
            $noteFinale = $noteComposition ?? null;
        } else {
            // Pour collège/lycée : (Note Cours + (Note Composition * 2)) / 3
            if ($noteCours === null && $noteComposition === null) {
                $noteFinale = null;
            } elseif ($noteCours === null) {
                $noteFinale = $noteComposition;
            } elseif ($noteComposition === null) {
                $noteFinale = $noteCours;
            } else {
                $noteFinale = ($noteCours + ($noteComposition * 2)) / 3;
            }
        }

        $note->update([
            'note_cours' => $noteCours,
            'note_composition' => $noteComposition,
            'note_finale' => $noteFinale,
            'note_sur' => $noteFinale,
            'coefficient' => $request->coefficient,
            'type_evaluation' => $request->type_evaluation,
            'titre' => $request->titre,
            'commentaire' => $request->commentaire,
            'date_evaluation' => $request->date_evaluation,
            'periode' => $request->periode,
        ]);

        return redirect()->route('notes.eleve', ['eleve' => $note->eleve_id, 'periode' => $note->periode])
            ->with('success', 'Note mise à jour avec succès. La moyenne et le coefficient ont été recalculés.');
    }

    /**
     * Afficher le formulaire pour ajouter une note à un élève individuel
     */
    public function createForEleve($eleveId)
    {
        $user = auth()->user();
        $eleve = Eleve::with(['utilisateur', 'classe'])->findOrFail($eleveId);
        
        // Vérifier les permissions
        if ($user->isTeacher()) {
            $enseignant = $user->enseignant;
            $hasAccess = $eleve->classe->emploisTemps()->where('enseignant_id', $enseignant->id)->actif()->pourAnneeActive()->exists();
                
            if (!$hasAccess) {
                abort(403, 'Vous n\'avez pas accès à cet élève.');
            }
            
            $enseignants = collect([$enseignant]);
            $matieres = Matiere::actif()
                ->whereHas('emploisTemps', function ($query) use ($enseignant, $eleve) {
                    $query->where('enseignant_id', $enseignant->id)
                        ->where('classe_id', $eleve->classe_id)
                        ->actif()->pourAnneeActive();
                })
                ->orderBy('nom')
                ->get();
        } elseif ($user->isAdmin() || $user->role === 'personnel_admin') {
            $enseignants = Enseignant::listeDeroulante();
            $matieres = Matiere::actif()
                ->whereHas('emploisTemps', function ($query) use ($eleve) {
                    $query->where('classe_id', $eleve->classe_id)->where('actif', true);
                })
                ->orderBy('nom')
                ->get();
        } else {
            abort(403, 'Vous n\'êtes pas autorisé.');
        }
        
        return view('notes.create-eleve', compact('eleve', 'matieres', 'enseignants'));
    }

    /**
     * Enregistrer une note pour un élève individuel
     */
    public function storeForEleve(Request $request, $eleveId)
    {
        $request->validate([
            'matiere_id' => 'required|exists:matieres,id',
            'enseignant_id' => 'required|exists:enseignants,id',
            'note_cours' => 'nullable|numeric|min:0|max:20',
            'note_composition' => 'nullable|numeric|min:0|max:20',
            'coefficient' => 'required|numeric|min:1|max:10',
            'type_evaluation' => 'required|in:devoir,controle,examen,oral,tp',
            'periode' => 'required|in:trimestre1,trimestre2,trimestre3',
            'date_evaluation' => 'required|date',
            'titre' => 'nullable|string|max:255',
            'commentaire' => 'nullable|string|max:1000',
        ]);

        $eleve = Eleve::with('utilisateur')->findOrFail($eleveId);
        $classe = $eleve->classe;
        $isPrimaire = $classe->isPrimaire();
        $noteMax = $isPrimaire ? 10 : 20;
        $niveauTexte = $isPrimaire ? 'primaire/préscolaire' : 'collège/lycée';
        
        // Validation supplémentaire selon le niveau
        if (isset($request->note_cours) && $request->note_cours !== null && $request->note_cours > $noteMax) {
            return redirect()->back()
                ->with('error', "⚠️ Erreur : La note de cours ne peut pas être supérieure à {$noteMax}. La note maximale pour le {$niveauTexte} est {$noteMax}.")
                ->withInput();
        }
        if (isset($request->note_composition) && $request->note_composition !== null && $request->note_composition > $noteMax) {
            return redirect()->back()
                ->with('error', "⚠️ Erreur : La note de composition ne peut pas être supérieure à {$noteMax}. La note maximale pour le {$niveauTexte} est {$noteMax}.")
                ->withInput();
        }
        
        // Vérifier les permissions
        $user = auth()->user();
        if ($user->isTeacher()) {
            $enseignant = $user->enseignant;
            $hasAccess = $classe->emploisTemps()->where('enseignant_id', $enseignant->id)->actif()->pourAnneeActive()->exists();
                
            if (!$hasAccess) {
                abort(403, 'Vous n\'avez pas accès à cet élève.');
            }
        }
        
        $noteCours = !empty($request->note_cours) && $request->note_cours !== '' ? $request->note_cours : null;
        $noteComposition = !empty($request->note_composition) && $request->note_composition !== '' ? $request->note_composition : null;
        
        // Pour le primaire : ne créer une note que si une note de composition est saisie
        if ($isPrimaire) {
            if ($noteComposition === null) {
                return redirect()->back()
                    ->with('error', "⚠️ Erreur : Au primaire, une note de composition doit être saisie. Laissez vide si vous ne souhaitez pas enregistrer de note.")
                    ->withInput();
            }
            $noteCours = null; // Forcer null pour note_cours au primaire
        }
        
        // Calculer la note finale selon le niveau
        if ($isPrimaire) {
            // Pour primaire : note finale = note composition
            $noteFinale = $noteComposition ?? null;
        } else {
            // Pour collège/lycée : (Note Cours + (Note Composition * 2)) / 3
            if ($noteCours === null && $noteComposition === null) {
                $noteFinale = null;
            } elseif ($noteCours === null) {
                $noteFinale = $noteComposition;
            } elseif ($noteComposition === null) {
                $noteFinale = $noteCours;
            } else {
                $noteFinale = ($noteCours + ($noteComposition * 2)) / 3;
            }
        }
        
        Note::create([
            'eleve_id' => $eleveId,
            'matiere_id' => $request->matiere_id,
            'enseignant_id' => $request->enseignant_id,
            'note_cours' => $noteCours,
            'note_composition' => $noteComposition,
            'note_finale' => $noteFinale,
            'note_sur' => $noteFinale ?? 20,
            'type_evaluation' => $request->type_evaluation,
            'titre' => $request->titre,
            'commentaire' => $request->commentaire,
            'date_evaluation' => $request->date_evaluation,
            'periode' => $request->periode,
            'coefficient' => $request->coefficient,
        ]);

        return redirect()->route('notes.eleve', $eleveId)
            ->with('success', 'Note ajoutée avec succès pour ' . $eleve->utilisateur->prenom . ' ' . $eleve->utilisateur->nom . '.');
    }

    /**
     * Supprimer une note
     */
    public function destroy(Note $note)
    {
        $eleveId = $note->eleve_id;
        $note->delete();

        return redirect()->route('notes.eleve', $eleveId)
            ->with('success', 'Note supprimée avec succès.');
    }

    /**
     * Mettre à jour une période scolaire
     */
    public function updatePeriodeScolaire(Request $request, $id)
    {
        $periode = \App\Models\PeriodeScolaire::findOrFail($id);
        $periode->update($this->validatePeriodeScolaireRequest($request));

        return response()->json([
            'success' => true,
            'message' => 'Période scolaire mise à jour avec succès',
        ]);
    }

    /**
     * Créer une nouvelle période scolaire
     */
    public function createPeriodeScolaire(Request $request)
    {
        $periode = \App\Models\PeriodeScolaire::create($this->validatePeriodeScolaireRequest($request));

        return response()->json([
            'success' => true,
            'message' => 'Période scolaire créée avec succès',
            'periode' => $periode,
        ]);
    }


    /**
     * Supprimer une période scolaire
     */
    public function deletePeriodeScolaire($id)
    {
        $periode = \App\Models\PeriodeScolaire::findOrFail($id);
        $periode->delete();

        return response()->json([
            'success' => true,
            'message' => 'Période scolaire supprimée avec succès'
        ]);
    }

    /**
     * Afficher la page d'accueil des tests mensuels
     */
    public function mensuelIndex()
    {
        // Vérifier les permissions
        if (!auth()->user()->hasPermission('notes.view')) {
            return redirect()->back()->with('error', 'Vous n\'êtes pas autorisé, veuillez contacter l\'administrateur.');
        }

        $anneeScolaireActive = \App\Models\AnneeScolaire::anneeActive()
            ?? \App\Models\AnneeScolaire::where('active', true)->first();

        if (!$anneeScolaireActive) {
            return redirect()->back()->with('error', 'Aucune année scolaire active trouvée.');
        }

        $classes = $this->classesMensuelAccessibles($anneeScolaireActive);

        // Mettre à jour l'effectif actuel de chaque classe
        foreach ($classes as $classe) {
            $classe->updateEffectifActuel();
        }

        // Vider le cache pour s'assurer d'avoir les données les plus récentes
        \Cache::forget('classes_with_students_' . $anneeScolaireActive->id);

        return view('notes.mensuel.index', compact('classes', 'anneeScolaireActive'));
    }

    /**
     * Afficher les tests mensuels d'une classe
     */
    public function mensuelClasse(Request $request, Classe $classe)
    {
        // Vérifier les permissions
        if (!auth()->user()->hasPermission('notes.view')) {
            return redirect()->back()->with('error', 'Vous n\'êtes pas autorisé, veuillez contacter l\'administrateur.');
        }

        // Vérifier l'accès à la classe pour les enseignants
        $user = auth()->user();
        if ($user->isTeacher()) {
            $enseignant = $user->enseignant;
            $hasAccess = $classe->emploisTemps()->where('enseignant_id', $enseignant->id)->actif()->pourAnneeActive()->exists();
                
            if (!$hasAccess) {
                return redirect()->back()->with('error', 'Vous n\'avez pas accès à cette classe.');
            }
        }

        extract($this->resolvePeriodeMensuelle($request));

        // Vider le cache pour s'assurer que les données sont à jour
        \Cache::forget('tests_mensuels_' . $classe->id . '_' . $mois . '_' . $annee);

        // Récupérer les tests mensuels de la classe pour le mois/année sélectionnés
        $tests = TestMensuel::with(['eleve.utilisateur', 'matiere', 'enseignant.utilisateur'])
            ->parClasse($classe->id)
            ->parPeriode($mois, $annee)
            ->orderBy('eleve_id')
            ->orderBy('matiere_id')
            ->get();

        // Récupérer les élèves de la classe pour l'année scolaire active
        if (!$anneeScolaireActive) {
            return redirect()->back()->with('error', 'Aucune année scolaire active trouvée.');
        }

        $eleves = $classe->eleves()
            ->where('annee_scolaire_id', $anneeScolaireActive->id)
            ->where('actif', true)
            ->with('utilisateur')
            ->orderBy('id', 'asc')
            ->get();
            
        // Mettre à jour l'effectif actuel de la classe
        $classe->updateEffectifActuel();

        // Récupérer les matières de la classe
        $matieres = $classe->matieres()->get();

        return view('notes.mensuel.classe', compact('classe', 'tests', 'eleves', 'matieres', 'mois', 'annee', 'moisListe', 'anneesDisponibles', 'anneeScolaireActive'));
    }

    /**
     * Afficher le formulaire de saisie des tests mensuels
     */
    public function mensuelSaisir(Request $request, Classe $classe)
    {
        // Vérifier les permissions
        if (!auth()->user()->hasPermission('notes.create')) {
            return redirect()->back()->with('error', 'Vous n\'êtes pas autorisé, veuillez contacter l\'administrateur.');
        }

        // Vérifier l'accès à la classe pour les enseignants
        $user = auth()->user();
        if ($user->isTeacher()) {
            $enseignant = $user->enseignant;
            $hasAccess = $classe->emploisTemps()->where('enseignant_id', $enseignant->id)->actif()->pourAnneeActive()->exists();
                
            if (!$hasAccess) {
                return redirect()->back()->with('error', 'Vous n\'avez pas accès à cette classe.');
            }
        }

        $mois = $request->get('mois', date('n'));
        $annee = $request->get('annee', date('Y'));

        // Récupérer les élèves de la classe pour l'année scolaire active, triés par prénom
        $anneeScolaireActive = \App\Models\AnneeScolaire::where('active', true)->first();
        $elevesQuery = \App\Models\Eleve::where('eleves.classe_id', $classe->id)
            ->where('eleves.annee_scolaire_id', $anneeScolaireActive->id)
            ->where('eleves.actif', true);
        
        $eleves = $elevesQuery->join('utilisateurs', 'eleves.utilisateur_id', '=', 'utilisateurs.id')
            ->orderBy('utilisateurs.prenom', 'asc')
            ->orderBy('utilisateurs.nom', 'asc')
            ->select('eleves.*')
            ->with('utilisateur')
            ->get();
        
        // Ajouter les attributs matricule, nom, prenom pour compatibilité avec la vue
        $eleves->each(function($eleve) {
            $eleve->matricule = $eleve->numero_etudiant;
            $eleve->nom = $eleve->utilisateur->nom;
            $eleve->prenom = $eleve->utilisateur->prenom;
        });
            
        // Mettre à jour l'effectif actuel de la classe
        $classe->updateEffectifActuel();

        // Récupérer les enseignants selon le rôle de l'utilisateur
        if ($user->isTeacher()) {
            // Enseignant voit seulement lui-même
            $enseignants = collect([$user->enseignant])->filter();
        } else {
            // Admin et Personnel Admin voient tous les enseignants de la classe
            $enseignants = \App\Models\Enseignant::with(['utilisateur', 'emploisTemps.matiere'])
                ->pourAnneeActive()
                ->whereHas('emploisTemps', function($query) use ($classe) {
                    $query->where('classe_id', $classe->id)
                          ->where('actif', true);
                })
                ->get();
        }

        $matieres = \App\Models\Matiere::listeDeroulante();

        // Récupérer les tests existants pour éviter les doublons
        $testsExistants = TestMensuel::parClasse($classe->id)
            ->parPeriode($mois, $annee)
            ->get()
            ->keyBy(function($test) {
                return $test->eleve_id . '_' . $test->matiere_id;
            });

        // Créer un tableau des mois
        $moisListe = [
            1 => 'Janvier', 2 => 'Février', 3 => 'Mars', 4 => 'Avril',
            5 => 'Mai', 6 => 'Juin', 7 => 'Juillet', 8 => 'Août',
            9 => 'Septembre', 10 => 'Octobre', 11 => 'Novembre', 12 => 'Décembre'
        ];

        return view('notes.mensuel.saisir', compact('classe', 'eleves', 'matieres', 'enseignants', 'mois', 'annee', 'moisListe', 'testsExistants'));
    }

    /**
     * Enregistrer les tests mensuels
     */
    public function mensuelStore(Request $request)
    {
        // Vérifier les permissions
        if (!auth()->user()->hasPermission('notes.create')) {
            return redirect()->back()->with('error', 'Vous n\'êtes pas autorisé, veuillez contacter l\'administrateur.');
        }

        $request->validate([
            'classe_id' => 'required|exists:classes,id',
            'mois' => 'required|integer|between:1,12',
            'annee' => 'required|integer|min:2020|max:2030',
            'enseignant_id' => 'required|exists:enseignants,id',
            'matiere_id' => 'required|exists:matieres,id',
            'notes' => 'required|array',
            'notes.*.eleve_id' => 'required|exists:eleves,id',
            'notes.*.note' => 'nullable|numeric|min:0|max:20',
            'notes.*.coefficient' => 'required|integer|min:1|max:10'
        ]);

        $classeId = $request->classe_id;
        $enseignantId = $request->enseignant_id;
        $matiereId = $request->matiere_id;
        $mois = $request->mois;
        $annee = $request->annee;
        $createdBy = auth()->id();

        // Récupérer tous les élèves de la classe pour l'année scolaire active
        $anneeScolaireActive = \App\Models\AnneeScolaire::where('active', true)->first();
        $tousLesEleves = \App\Models\Eleve::where('eleves.classe_id', $classeId)
            ->where('eleves.annee_scolaire_id', $anneeScolaireActive->id)
            ->where('eleves.actif', true)
            ->pluck('id')
            ->toArray();

        // Créer un tableau des notes saisies indexé par eleve_id
        $notesSaisies = [];
        foreach ($request->notes as $noteData) {
            if (!empty($noteData['note']) || $noteData['note'] === '0' || $noteData['note'] === 0) {
                $notesSaisies[$noteData['eleve_id']] = [
                    'note' => floatval($noteData['note']),
                    'coefficient' => intval($noteData['coefficient'])
                ];
            }
        }

        DB::beginTransaction();
        try {
            // Traiter tous les élèves de la classe
            foreach ($tousLesEleves as $eleveId) {
                // Vérifier si un test existe déjà
                $testExistant = TestMensuel::where('eleve_id', $eleveId)
                    ->where('matiere_id', $matiereId)
                    ->where('mois', $mois)
                    ->where('annee', $annee)
                    ->first();

                // Déterminer la note et le coefficient
                if (isset($notesSaisies[$eleveId])) {
                    // L'élève a une note saisie
                    $note = $notesSaisies[$eleveId]['note'];
                    $coefficient = $notesSaisies[$eleveId]['coefficient'];
                } else {
                    // L'élève n'a pas de note, attribuer 0.00
                    $note = 0.00;
                    // Utiliser le coefficient par défaut (1) ou celui de la matière
                    $matiere = \App\Models\Matiere::find($matiereId);
                    $coefficient = $matiere ? $matiere->coefficient : 1;
                }

                if ($testExistant) {
                    // Mettre à jour le test existant
                    $testExistant->update([
                        'enseignant_id' => $enseignantId,
                        'note' => $note,
                        'coefficient' => $coefficient
                    ]);
                } else {
                    // Créer un nouveau test
                    TestMensuel::create([
                        'eleve_id' => $eleveId,
                        'classe_id' => $classeId,
                        'matiere_id' => $matiereId,
                        'enseignant_id' => $enseignantId,
                        'mois' => $mois,
                        'annee' => $annee,
                        'note' => $note,
                        'coefficient' => $coefficient,
                        'created_by' => $createdBy
                    ]);
                }
            }

            DB::commit();

            // Redirection différente selon le rôle
            if (auth()->user()->isTeacher()) {
                return redirect()->route('teacher.classes')
                    ->with('success', 'Tests mensuels enregistrés avec succès');
            } else {
                return redirect()->route('notes.mensuel.classe', $classeId)
                    ->with('success', 'Tests mensuels enregistrés avec succès')
                    ->with('mois', $mois)
                    ->with('annee', $annee);
            }

        } catch (\Exception $e) {
            DB::rollback();
            return redirect()->back()
                ->with('error', 'Erreur lors de l\'enregistrement des tests mensuels: ' . $e->getMessage())
                ->withInput();
        }
    }

    /**
     * Afficher le formulaire pour ajouter un test mensuel à un élève individuel
     */
    public function mensuelCreateForEleve($eleveId)
    {
        $user = auth()->user();
        $eleve = Eleve::with(['utilisateur', 'classe'])->findOrFail($eleveId);
        
        // Vérifier les permissions
        if ($user->isTeacher()) {
            $enseignant = $user->enseignant;
            $hasAccess = $eleve->classe->emploisTemps()->where('enseignant_id', $enseignant->id)->actif()->pourAnneeActive()->exists();
                
            if (!$hasAccess) {
                abort(403, 'Vous n\'avez pas accès à cet élève.');
            }
            
            $enseignants = collect([$enseignant]);
            $matieres = Matiere::actif()
                ->whereHas('emploisTemps', function ($query) use ($enseignant, $eleve) {
                    $query->where('enseignant_id', $enseignant->id)
                        ->where('classe_id', $eleve->classe_id)
                        ->actif()->pourAnneeActive();
                })
                ->orderBy('nom')
                ->get();
        } elseif ($user->isAdmin() || $user->role === 'personnel_admin') {
            $enseignants = Enseignant::listeDeroulante();
            $matieres = Matiere::actif()
                ->whereHas('emploisTemps', function ($query) use ($eleve) {
                    $query->where('classe_id', $eleve->classe_id)->where('actif', true);
                })
                ->orderBy('nom')
                ->get();
        } else {
            abort(403, 'Vous n\'êtes pas autorisé.');
        }
        
        // Créer un tableau des mois
        $moisListe = [
            1 => 'Janvier', 2 => 'Février', 3 => 'Mars', 4 => 'Avril',
            5 => 'Mai', 6 => 'Juin', 7 => 'Juillet', 8 => 'Août',
            9 => 'Septembre', 10 => 'Octobre', 11 => 'Novembre', 12 => 'Décembre'
        ];
        
        // Récupérer l'année scolaire active pour déterminer l'année par défaut
        $anneeScolaireActive = \App\Models\AnneeScolaire::where('active', true)->first();
        $annee = $anneeScolaireActive ? $anneeScolaireActive->date_debut->year : date('Y');
        
        return view('notes.mensuel.create-eleve', compact('eleve', 'matieres', 'enseignants', 'moisListe', 'annee'));
    }

    /**
     * Enregistrer un test mensuel pour un élève individuel
     */
    public function mensuelStoreForEleve(Request $request, $eleveId)
    {
        $request->validate([
            'matiere_id' => 'required|exists:matieres,id',
            'enseignant_id' => 'required|exists:enseignants,id',
            'mois' => 'required|integer|between:1,12',
            'annee' => 'required|integer|min:2020|max:2030',
            'note' => 'required|numeric|min:0|max:20',
            'coefficient' => 'required|integer|min:1|max:10',
        ]);

        $eleve = Eleve::with(['classe', 'utilisateur'])->findOrFail($eleveId);
        
        // Vérifier les permissions
        $user = auth()->user();
        if ($user->isTeacher()) {
            $enseignant = $user->enseignant;
            $hasAccess = $eleve->classe->emploisTemps()->where('enseignant_id', $enseignant->id)->actif()->pourAnneeActive()->exists();
                
            if (!$hasAccess) {
                abort(403, 'Vous n\'avez pas accès à cet élève.');
            }
        }
        
        // Vérifier si un test existe déjà pour cet élève, cette matière, ce mois et cette année
        $testExistant = TestMensuel::where('eleve_id', $eleveId)
            ->where('matiere_id', $request->matiere_id)
            ->where('mois', $request->mois)
            ->where('annee', $request->annee)
            ->first();

        if ($testExistant) {
            // Mettre à jour le test existant
            $testExistant->update([
                'enseignant_id' => $request->enseignant_id,
                'note' => $request->note,
                'coefficient' => $request->coefficient
            ]);
            
            $message = 'Test mensuel mis à jour avec succès pour ' . $eleve->utilisateur->prenom . ' ' . $eleve->utilisateur->nom . '.';
        } else {
            // Créer un nouveau test
            TestMensuel::create([
                'eleve_id' => $eleveId,
                'classe_id' => $eleve->classe_id,
                'matiere_id' => $request->matiere_id,
                'enseignant_id' => $request->enseignant_id,
                'mois' => $request->mois,
                'annee' => $request->annee,
                'note' => $request->note,
                'coefficient' => $request->coefficient,
                'created_by' => auth()->id()
            ]);
            
            $message = 'Test mensuel ajouté avec succès pour ' . $eleve->utilisateur->prenom . ' ' . $eleve->utilisateur->nom . '.';
        }

        return redirect()->route('notes.mensuel.classe', $eleve->classe_id)
            ->with('success', $message)
            ->with('mois', $request->mois)
            ->with('annee', $request->annee);
    }

    /**
     * Afficher les détails des tests mensuels d'un élève
     */
    public function mensuelEleveDetails(Request $request, $eleveId)
    {
        // Vérifier les permissions
        if (!auth()->user()->hasPermission('notes.view')) {
            return redirect()->back()->with('error', 'Vous n\'êtes pas autorisé, veuillez contacter l\'administrateur.');
        }

        extract($this->resolvePeriodeMensuelle($request));

        $eleve = Eleve::with(['utilisateur', 'classe'])->findOrFail($eleveId);

        if ($anneeScolaireActive && (int) $eleve->annee_scolaire_id !== (int) $anneeScolaireActive->id) {
            return redirect()->back()->with('error', 'Cet élève n\'appartient pas à l\'année scolaire active.');
        }
        
        // Vérifier l'accès à l'élève pour les enseignants
        $user = auth()->user();
        if ($user->isTeacher()) {
            $enseignant = $user->enseignant;
            $hasAccess = $eleve->classe->emploisTemps()->where('enseignant_id', $enseignant->id)->actif()->pourAnneeActive()->exists();
                
            if (!$hasAccess) {
                return redirect()->back()->with('error', 'Vous n\'avez pas accès à cet élève.');
            }
        }

        // Récupérer les tests mensuels de l'élève pour le mois/année
        $tests = TestMensuel::with(['matiere', 'enseignant.utilisateur'])
            ->where('eleve_id', $eleveId)
            ->parPeriode($mois, $annee)
            ->get();

        // Calculer la moyenne
        $moyenne = TestMensuel::calculerMoyenneMensuelle($eleveId, $mois, $annee) ?? 0.00;

        return view('notes.mensuel.eleve-details', compact(
            'eleve', 'tests', 'moyenne', 'mois', 'annee', 'moisListe', 'anneesDisponibles', 'anneeScolaireActive'
        ));
    }

    /**
     * Afficher les résultats des tests mensuels
     */
    public function mensuelResultats(Request $request, Classe $classe)
    {
        // Vérifier les permissions
        if (!auth()->user()->hasPermission('notes.view')) {
            return redirect()->back()->with('error', 'Vous n\'êtes pas autorisé, veuillez contacter l\'administrateur.');
        }

        // Vérifier l'accès à la classe pour les enseignants
        $user = auth()->user();
        if ($user->isTeacher()) {
            $enseignant = $user->enseignant;
            $hasAccess = $classe->emploisTemps()->where('enseignant_id', $enseignant->id)->actif()->pourAnneeActive()->exists();
                
            if (!$hasAccess) {
                return redirect()->back()->with('error', 'Vous n\'avez pas accès à cette classe.');
            }
        }

        extract($this->resolvePeriodeMensuelle($request));

        if (!$anneeScolaireActive) {
            return redirect()->back()->with('error', 'Aucune année scolaire active trouvée.');
        }

        // Vider le cache pour s'assurer que les données sont à jour
        \Cache::forget('tests_mensuels_' . $classe->id . '_' . $mois . '_' . $annee);

        // Récupérer les tests mensuels de la classe
        $tests = TestMensuel::with(['eleve.utilisateur', 'matiere', 'enseignant.utilisateur'])
            ->parClasse($classe->id)
            ->parPeriode($mois, $annee)
            ->get();

        // Récupérer les élèves de la classe pour l'année scolaire active
        $eleves = $classe->eleves()
            ->where('annee_scolaire_id', $anneeScolaireActive->id)
            ->with('utilisateur')
            ->get();
            
        // Mettre à jour l'effectif actuel de la classe
        $classe->updateEffectifActuel();

        $resultats = $this->classerResultatsMensuels($eleves, $mois, $annee);

        return view('notes.mensuel.resultats', compact(
            'classe', 'tests', 'resultats', 'mois', 'annee', 'moisListe', 'anneesDisponibles', 'anneeScolaireActive'
        ));
    }

    /**
     * Afficher la version imprimable des résultats
     */
    public function mensuelResultatsImprimer(Request $request, Classe $classe)
    {
        // Vérifier les permissions
        if (!auth()->user()->hasPermission('notes.view')) {
            return redirect()->back()->with('error', 'Vous n\'êtes pas autorisé, veuillez contacter l\'administrateur.');
        }

        // Vérifier l'accès à la classe pour les enseignants
        $user = auth()->user();
        if ($user->isTeacher()) {
            $enseignant = $user->enseignant;
            $hasAccess = $classe->emploisTemps()->where('enseignant_id', $enseignant->id)->actif()->pourAnneeActive()->exists();
                
            if (!$hasAccess) {
                return redirect()->back()->with('error', 'Vous n\'avez pas accès à cette classe.');
            }
        }

        $mois = $request->get('mois', date('n'));
        $annee = $request->get('annee', date('Y'));

        // Vider le cache pour s'assurer que les données sont à jour
        \Cache::forget('tests_mensuels_' . $classe->id . '_' . $mois . '_' . $annee);

        // Récupérer les tests mensuels de la classe
        $tests = TestMensuel::with(['eleve.utilisateur', 'matiere', 'enseignant.utilisateur'])
            ->parClasse($classe->id)
            ->parPeriode($mois, $annee)
            ->get();

        // Récupérer les élèves de la classe pour l'année scolaire active
        $anneeScolaireActive = \App\Models\AnneeScolaire::where('active', true)->first();
        $eleves = $classe->eleves()
            ->where('annee_scolaire_id', $anneeScolaireActive->id)
            ->with('utilisateur')
            ->get();
            
        // Mettre à jour l'effectif actuel de la classe
        $classe->updateEffectifActuel();

        $resultats = $this->classerResultatsMensuels($eleves, $mois, $annee);

        // Calcul des statistiques
        $effectifTotal = $eleves->count();
        $isFilleFn = function($sexe) {
            if (!$sexe) return false;
            $s = strtolower(trim($sexe));
            return in_array($s, ['f', 'fille', 'femme', 'feminin', 'féminin']);
        };

        $effectifFilles = $eleves->filter(function($eleve) use ($isFilleFn) {
            return $eleve->utilisateur && $isFilleFn($eleve->utilisateur->sexe);
        })->count();

        $seuilReussite = $classe->seuil_reussite ?? 10;

        $nonComposeTotal = 0;
        $nonComposeFilles = 0;
        $moyennantTotal = 0;
        $moyennantFilles = 0;

        foreach ($resultats as $res) {
            $eleve = $res['eleve'];
            $moyenne = $res['moyenne'];
            $isFille = $eleve->utilisateur && $isFilleFn($eleve->utilisateur->sexe);

            $nonCompose = ($moyenne == 0);
            if ($nonCompose) {
                $nonComposeTotal++;
                if ($isFille) {
                    $nonComposeFilles++;
                }
            }

            $moyennant = ($moyenne >= $seuilReussite);
            if ($moyennant) {
                $moyennantTotal++;
                if ($isFille) {
                    $moyennantFilles++;
                }
            }
        }

        $composesTotal = max(0, $effectifTotal - $nonComposeTotal);
        $composesFilles = max(0, $effectifFilles - $nonComposeFilles);

        $nonMoyennantTotal = max(0, $effectifTotal - $moyennantTotal);
        $nonMoyennantFilles = max(0, $effectifFilles - $moyennantFilles);

        $stats = [
            'effectifs' => [
                'total' => $effectifTotal,
                'filles' => $effectifFilles,
            ],
            'composes' => [
                'total' => $composesTotal,
                'filles' => $composesFilles,
            ],
            'non_composes' => [
                'total' => $nonComposeTotal,
                'filles' => $nonComposeFilles,
            ],
            'moyennant' => [
                'total' => $moyennantTotal,
                'filles' => $moyennantFilles,
                'pct_total' => $effectifTotal > 0 ? round(($moyennantTotal / $effectifTotal) * 100, 1) : 0,
                'pct_filles' => $effectifFilles > 0 ? round(($moyennantFilles / $effectifFilles) * 100, 1) : 0,
            ],
            'non_moyennant' => [
                'total' => $nonMoyennantTotal,
                'filles' => $nonMoyennantFilles,
                'pct_total' => $effectifTotal > 0 ? round(($nonMoyennantTotal / $effectifTotal) * 100, 1) : 0,
                'pct_filles' => $effectifFilles > 0 ? round(($nonMoyennantFilles / $effectifFilles) * 100, 1) : 0,
            ],
        ];

        // Créer un tableau des mois
        $moisListe = [
            1 => 'Janvier', 2 => 'Février', 3 => 'Mars', 4 => 'Avril',
            5 => 'Mai', 6 => 'Juin', 7 => 'Juillet', 8 => 'Août',
            9 => 'Septembre', 10 => 'Octobre', 11 => 'Novembre', 12 => 'Décembre'
        ];

        return view('notes.mensuel.resultats-imprimer', compact('classe', 'tests', 'resultats', 'mois', 'annee', 'moisListe', 'stats'));
    }

    /**
     * Formulaire de fusion : sélection de deux classes ou plus.
     */
    public function mensuelFusion(Request $request)
    {
        if (!auth()->user()->hasPermission('notes.view')) {
            return redirect()->back()->with('error', 'Vous n\'êtes pas autorisé, veuillez contacter l\'administrateur.');
        }

        extract($this->resolvePeriodeMensuelle($request));

        if (!$anneeScolaireActive) {
            return redirect()->back()->with('error', 'Aucune année scolaire active trouvée.');
        }

        $classes = $this->classesMensuelAccessibles($anneeScolaireActive);
        $classesSelectionnees = collect((array) $request->input('classes', []))
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->all();

        return view('notes.mensuel.fusion', compact(
            'classes', 'mois', 'annee', 'moisListe', 'anneesDisponibles', 'anneeScolaireActive', 'classesSelectionnees'
        ));
    }

    /**
     * Classement global des élèves des classes fusionnées.
     */
    public function mensuelResultatsFusion(Request $request)
    {
        if (!auth()->user()->hasPermission('notes.view')) {
            return redirect()->back()->with('error', 'Vous n\'êtes pas autorisé, veuillez contacter l\'administrateur.');
        }

        [$classes, $errorRedirect] = $this->resoudreClassesFusion($request);
        if ($errorRedirect) {
            return $errorRedirect;
        }

        extract($this->resolvePeriodeMensuelle($request));

        if (!$anneeScolaireActive) {
            return redirect()->route('notes.mensuel.fusion')->with('error', 'Aucune année scolaire active trouvée.');
        }

        $eleves = Eleve::actif()
            ->whereIn('classe_id', $classes->pluck('id'))
            ->where('annee_scolaire_id', $anneeScolaireActive->id)
            ->with(['utilisateur', 'classe'])
            ->get();

        $resultats = $this->classerResultatsMensuels($eleves, $mois, $annee);
        $nomsClasses = $classes->pluck('nom')->implode(', ');
        $queryFusion = http_build_query([
            'classes' => $classes->pluck('id')->all(),
            'mois' => $mois,
            'annee' => $annee,
        ]);

        return view('notes.mensuel.resultats-fusion', compact(
            'classes', 'resultats', 'mois', 'annee', 'moisListe', 'anneesDisponibles',
            'anneeScolaireActive', 'nomsClasses', 'queryFusion'
        ));
    }

    /**
     * Version imprimable du classement fusionné.
     */
    public function mensuelResultatsFusionImprimer(Request $request)
    {
        if (!auth()->user()->hasPermission('notes.view')) {
            return redirect()->back()->with('error', 'Vous n\'êtes pas autorisé, veuillez contacter l\'administrateur.');
        }

        [$classes, $errorRedirect] = $this->resoudreClassesFusion($request);
        if ($errorRedirect) {
            return $errorRedirect;
        }

        extract($this->resolvePeriodeMensuelle($request));

        if (!$anneeScolaireActive) {
            return redirect()->route('notes.mensuel.fusion')->with('error', 'Aucune année scolaire active trouvée.');
        }

        $eleves = Eleve::actif()
            ->whereIn('classe_id', $classes->pluck('id'))
            ->where('annee_scolaire_id', $anneeScolaireActive->id)
            ->with(['utilisateur', 'classe'])
            ->get();

        $resultats = $this->classerResultatsMensuels($eleves, $mois, $annee);
        $nomsClasses = $classes->pluck('nom')->implode(', ');
        $queryFusion = http_build_query([
            'classes' => $classes->pluck('id')->all(),
            'mois' => $mois,
            'annee' => $annee,
        ]);

        return view('notes.mensuel.resultats-fusion-imprimer', compact(
            'classes', 'resultats', 'mois', 'annee', 'moisListe', 'nomsClasses', 'queryFusion'
        ));
    }

    /**
     * Afficher la version imprimable du détail des notes
     */
    public function mensuelDetailNotesImprimer(Request $request, Classe $classe)
    {
        // Vérifier les permissions
        if (!auth()->user()->hasPermission('notes.view')) {
            return redirect()->back()->with('error', 'Vous n\'êtes pas autorisé, veuillez contacter l\'administrateur.');
        }

        // Vérifier l'accès à la classe pour les enseignants
        $user = auth()->user();
        if ($user->isTeacher()) {
            $enseignant = $user->enseignant;
            $hasAccess = $classe->emploisTemps()->where('enseignant_id', $enseignant->id)->actif()->pourAnneeActive()->exists();
                
            if (!$hasAccess) {
                return redirect()->back()->with('error', 'Vous n\'avez pas accès à cette classe.');
            }
        }

        $mois = $request->get('mois', date('n'));
        $annee = $request->get('annee', date('Y'));

        // Vider le cache pour s'assurer que les données sont à jour
        \Cache::forget('tests_mensuels_' . $classe->id . '_' . $mois . '_' . $annee);

        // Récupérer les tests mensuels de la classe
        $tests = TestMensuel::with(['eleve.utilisateur', 'matiere', 'enseignant.utilisateur'])
            ->parClasse($classe->id)
            ->parPeriode($mois, $annee)
            ->orderBy('eleve_id')
            ->orderBy('matiere_id')
            ->get();

        // Créer un tableau des mois
        $moisListe = [
            1 => 'Janvier', 2 => 'Février', 3 => 'Mars', 4 => 'Avril',
            5 => 'Mai', 6 => 'Juin', 7 => 'Juillet', 8 => 'Août',
            9 => 'Septembre', 10 => 'Octobre', 11 => 'Novembre', 12 => 'Décembre'
        ];

        return view('notes.mensuel.detail-notes-imprimer', compact('classe', 'tests', 'mois', 'annee', 'moisListe'));
    }

    /**
     * Afficher le formulaire de modification des tests mensuels
     */
    public function mensuelModifier(Request $request, Classe $classe)
    {
        // Vérifier les permissions
        if (!auth()->user()->hasPermission('notes.edit')) {
            return redirect()->back()->with('error', 'Vous n\'êtes pas autorisé, veuillez contacter l\'administrateur.');
        }

        // Vérifier l'accès à la classe pour les enseignants
        $user = auth()->user();
        if ($user->isTeacher()) {
            $enseignant = $user->enseignant;
            $hasAccess = $classe->emploisTemps()->where('enseignant_id', $enseignant->id)->actif()->pourAnneeActive()->exists();
                
            if (!$hasAccess) {
                return redirect()->back()->with('error', 'Vous n\'avez pas accès à cette classe.');
            }
        }

        $mois = $request->get('mois', date('n'));
        $annee = $request->get('annee', date('Y'));

        // Vider le cache pour s'assurer que les données sont à jour
        \Cache::forget('tests_mensuels_' . $classe->id . '_' . $mois . '_' . $annee);

        // Récupérer les tests mensuels de la classe pour le mois/année sélectionnés
        $tests = TestMensuel::with(['eleve.utilisateur', 'matiere', 'enseignant.utilisateur'])
            ->parClasse($classe->id)
            ->parPeriode($mois, $annee)
            ->orderBy('eleve_id')
            ->orderBy('matiere_id')
            ->get();

        // Créer un tableau des mois
        $moisListe = [
            1 => 'Janvier', 2 => 'Février', 3 => 'Mars', 4 => 'Avril',
            5 => 'Mai', 6 => 'Juin', 7 => 'Juillet', 8 => 'Août',
            9 => 'Septembre', 10 => 'Octobre', 11 => 'Novembre', 12 => 'Décembre'
        ];

        return view('notes.mensuel.modifier', compact('classe', 'tests', 'mois', 'annee', 'moisListe'));
    }

    /**
     * Afficher le formulaire de modification d'un test mensuel
     */
    public function mensuelEdit(TestMensuel $test)
    {
        // Vérifier les permissions
        if (!auth()->user()->hasPermission('notes.edit')) {
            return redirect()->back()->with('error', 'Vous n\'êtes pas autorisé, veuillez contacter l\'administrateur.');
        }

        // Charger les relations nécessaires
        $test->load(['eleve.utilisateur', 'eleve.classe', 'matiere', 'enseignant.utilisateur']);
        
        return view('notes.mensuel.edit', compact('test'));
    }

    /**
     * Mettre à jour un test mensuel
     */
    public function mensuelUpdate(Request $request, TestMensuel $test)
    {
        // Vérifier les permissions
        if (!auth()->user()->hasPermission('notes.edit')) {
            return redirect()->back()->with('error', 'Vous n\'êtes pas autorisé, veuillez contacter l\'administrateur.');
        }

        $request->validate([
            'note' => 'required|numeric|min:0|max:20',
            'coefficient' => 'required|integer|min:1|max:10'
        ]);

        $test->update([
            'note' => $request->note,
            'coefficient' => $request->coefficient
        ]);

        // Rafraîchir le modèle pour s'assurer que les données sont à jour
        $test->refresh();
        
        // Charger la relation eleve si nécessaire pour obtenir la classe
        if (!$test->relationLoaded('eleve')) {
            $test->load('eleve');
        }
        
        // Obtenir l'ID de la classe (depuis le test ou depuis l'élève)
        $classeId = $test->classe_id ?? $test->eleve->classe_id ?? null;
        
        if (!$classeId) {
            return redirect()->back()->with('error', 'Impossible de déterminer la classe. Veuillez réessayer.');
        }

        return redirect()->route('notes.mensuel.modifier', [
            'classe' => $classeId,
            'mois' => $test->mois,
            'annee' => $test->annee
        ])
            ->with('success', 'Note modifiée avec succès');
    }

    /**
     * Supprimer un test mensuel
     */
    public function mensuelDestroy(TestMensuel $test)
    {
        // Vérifier les permissions
        if (!auth()->user()->hasPermission('notes.delete')) {
            return redirect()->back()->with('error', 'Vous n\'êtes pas autorisé, veuillez contacter l\'administrateur.');
        }

        $classeId = $test->classe_id;
        $mois = $test->mois;
        $annee = $test->annee;

        $test->delete();

        return redirect()->route('notes.mensuel.modifier', [
            'classe' => $classeId,
            'mois' => $mois,
            'annee' => $annee
        ])
            ->with('success', 'Note supprimée avec succès');
    }

    /**
     * Afficher le formulaire de sélection pour la fiche de notes
     */
    public function ficheNotesSelection()
    {
        // Vérifier les permissions
        if (!auth()->user()->hasPermission('notes.view')) {
            return redirect()->back()->with('error', 'Vous n\'êtes pas autorisé, veuillez contacter l\'administrateur.');
        }
        
        $user = auth()->user();
        $anneeScolaireActive = \App\Models\AnneeScolaire::anneeActive();
        
        if (!$anneeScolaireActive) {
            return redirect()->back()->with('error', 'Aucune année scolaire active trouvée.');
        }
        
        // Récupérer les classes selon le rôle
        if ($user->isAdmin() || $user->role === 'personnel_admin') {
            $classes = Classe::actif()->visiblesPourUtilisateur()
                ->whereHas('eleves', function($query) use ($anneeScolaireActive) {
                    $query->where('annee_scolaire_id', $anneeScolaireActive->id);
                })
                ->get();
            $enseignants = Enseignant::listeDeroulante();
        } else if ($user->isTeacher()) {
            $enseignant = $user->enseignant;
            $classes = Classe::actif()->visiblesPourUtilisateur()
                ->whereHas('emploisTemps', function($query) use ($enseignant) {
                    $query->where('enseignant_id', $enseignant->id)->actif()->pourAnneeActive();
                })
                ->whereHas('eleves', function($query) use ($anneeScolaireActive) {
                    $query->where('annee_scolaire_id', $anneeScolaireActive->id);
                })
                ->get();
            $enseignants = collect([$enseignant]);
        } else {
            $classes = collect();
            $enseignants = collect();
        }
        
        $matieres = Matiere::listeDeroulante();
        
        return view('notes.fiche-selection', compact('classes', 'enseignants', 'matieres', 'anneeScolaireActive'));
    }

    /**
     * Générer la fiche de notes pour l'enseignant (format A4 paysage)
     */
    public function ficheNotes(Request $request, $classeId, $enseignantId, $matiereId)
    {
        // Récupérer l'année scolaire active
        $anneeScolaireActive = \App\Models\AnneeScolaire::anneeActive();
        
        if (!$anneeScolaireActive) {
            return redirect()->back()->with('error', 'Aucune année scolaire active trouvée. Veuillez activer une année scolaire.');
        }
        
        // Récupérer les mois sélectionnés
        $moisSelectionnes = $request->input('mois', []);
        
        if (empty($moisSelectionnes)) {
            return redirect()->back()->with('error', 'Veuillez sélectionner au moins un mois.');
        }
        
        // Convertir les mois en entiers et les trier
        $moisSelectionnes = array_map('intval', $moisSelectionnes);
        sort($moisSelectionnes);
        
        // Récupérer la classe
        $classe = Classe::findOrFail($classeId);
        
        // Récupérer l'enseignant
        $enseignant = Enseignant::with('utilisateur')->findOrFail($enseignantId);
        
        // Récupérer la matière
        $matiere = Matiere::findOrFail($matiereId);
        
        // Récupérer les élèves de la classe pour l'année scolaire active, triés par prénom puis nom
        $eleves = Eleve::where('eleves.classe_id', $classeId)
            ->where('eleves.annee_scolaire_id', $anneeScolaireActive->id)
            ->where('eleves.actif', true)
            ->join('utilisateurs', 'eleves.utilisateur_id', '=', 'utilisateurs.id')
            ->select('eleves.*')
            ->orderBy('utilisateurs.prenom', 'asc')
            ->orderBy('utilisateurs.nom', 'asc')
            ->with('utilisateur')
            ->get();
        
        // Récupérer les informations de l'établissement
        $etablissement = \App\Models\Etablissement::principal();
        
        // Noms des mois en français
        $nomsMois = [
            1 => 'Janvier', 2 => 'Février', 3 => 'Mars', 4 => 'Avril',
            5 => 'Mai', 6 => 'Juin', 7 => 'Juillet', 8 => 'Août',
            9 => 'Septembre', 10 => 'Octobre', 11 => 'Novembre', 12 => 'Décembre'
        ];
        
        // Préparer les données des élèves avec leurs notes
        $elevesAvecNotes = [];
        $annee = $anneeScolaireActive->date_debut->year;
        
        foreach ($eleves as $eleve) {
            // Récupérer les notes de l'élève pour cette matière
            $notes = Note::where('eleve_id', $eleve->id)
                ->where('matiere_id', $matiereId)
                ->where('enseignant_id', $enseignantId)
                ->get();
            
            // Calculer les moyennes des notes cours et composition
            $sommeNoteCours = 0;
            $sommeNoteComposition = 0;
            $nombreNotesCours = 0;
            $nombreNotesComposition = 0;
            
            foreach ($notes as $note) {
                if ($note->note_cours !== null) {
                    $sommeNoteCours += $note->note_cours;
                    $nombreNotesCours++;
                }
                if ($note->note_composition !== null) {
                    $sommeNoteComposition += $note->note_composition;
                    $nombreNotesComposition++;
                }
            }
            
            $moyenneCours = $nombreNotesCours > 0 ? round($sommeNoteCours / $nombreNotesCours, 2) : null;
            $moyenneComposition = $nombreNotesComposition > 0 ? round($sommeNoteComposition / $nombreNotesComposition, 2) : null;
            
            // Récupérer les tests mensuels pour les mois sélectionnés
            $notesMensuelles = [];
            foreach ($moisSelectionnes as $mois) {
                $testMensuel = TestMensuel::where('eleve_id', $eleve->id)
                    ->where('matiere_id', $matiereId)
                    ->where('enseignant_id', $enseignantId)
                    ->where('mois', $mois)
                    ->where('annee', $annee)
                    ->first();
                
                $notesMensuelles[$mois] = $testMensuel ? $testMensuel->note : null;
            }
            
            $elevesAvecNotes[] = [
                'eleve' => $eleve,
                'notes_mensuelles' => $notesMensuelles,
                'moyenne_cours' => $moyenneCours,
                'moyenne_composition' => $moyenneComposition
            ];
        }
        
        // Diviser les élèves en groupes de 30 pour la pagination
        $elevesParPage = collect($elevesAvecNotes)->chunk(30);
        
        return view('notes.fiche-notes', compact(
            'classe',
            'enseignant',
            'matiere',
            'elevesAvecNotes',
            'elevesParPage',
            'anneeScolaireActive',
            'etablissement',
            'moisSelectionnes',
            'nomsMois'
        ));
    }

    /**
     * Vérifier l'authenticité d'un bulletin via le token QR code
     */
    public function verifierBulletin(Request $request, $token)
    {
        try {
            // Décoder le token
            $decoded = json_decode(base64_decode($token), true);
            
            if (!$decoded || !isset($decoded['e']) || !isset($decoded['c']) || !isset($decoded['p']) || !isset($decoded['a']) || !isset($decoded['h'])) {
                return view('notes.bulletin-verify', [
                    'valid' => false,
                    'message' => 'Token invalide'
                ]);
            }
            
            // Récupérer les données
            $eleveId = $decoded['e'];
            $classeId = $decoded['c'];
            $periode = $decoded['p'];
            $anneeScolaireId = $decoded['a'];
            $hash = $decoded['h'];
            
            // Récupérer l'élève
            $eleve = Eleve::with(['utilisateur', 'classe'])->find($eleveId);
            if (!$eleve) {
                return view('notes.bulletin-verify', [
                    'valid' => false,
                    'message' => 'Élève non trouvé'
                ]);
            }
            
            // Calculer la moyenne générale
            $moyenneGenerale = $this->calculerMoyenneGeneralePeriode($eleveId, $periode);
            
            // Vérifier le hash
            $dataToHash = $eleveId . '|' . $classeId . '|' . $periode . '|' . $anneeScolaireId . '|' . number_format($moyenneGenerale, 2);
            $expectedHash = hash_hmac('sha256', $dataToHash, config('app.key'));
            
            if ($hash !== $expectedHash) {
                return view('notes.bulletin-verify', [
                    'valid' => false,
                    'message' => 'Le bulletin a été modifié ou n\'est pas authentique',
                    'eleve' => $eleve,
                    'periode' => $periode
                ]);
            }
            
            // Récupérer l'année scolaire
            $anneeScolaire = \App\Models\AnneeScolaire::find($anneeScolaireId);
            
            // Récupérer les notes détaillées
            $notesDetaillees = $this->getNotesDetailleesElevePeriode($eleveId, $periode);
            
            return view('notes.bulletin-verify', [
                'valid' => true,
                'message' => 'Ce bulletin est authentique et vérifié',
                'eleve' => $eleve,
                'classe' => $eleve->classe,
                'periode' => $periode,
                'anneeScolaire' => $anneeScolaire,
                'moyenneGenerale' => $moyenneGenerale,
                'notes' => $notesDetaillees
            ]);
            
        } catch (\Exception $e) {
            return view('notes.bulletin-verify', [
                'valid' => false,
                'message' => 'Erreur lors de la vérification: ' . $e->getMessage()
            ]);
        }
    }

    /**
     * Calculer la moyenne trimestrielle d'un élève à partir des tests mensuels
     */
    private function calculerMoyenneTrimestrielle($eleveId, $periode)
    {
        if (!$periode || !$periode->date_debut || !$periode->date_fin) {
            return null;
        }

        // Récupérer tous les tests mensuels de l'élève dans la période
        $dateDebut = \Carbon\Carbon::parse($periode->date_debut);
        $dateFin = \Carbon\Carbon::parse($periode->date_fin);

        // Récupérer tous les tests mensuels de l'élève
        $tests = \App\Models\TestMensuel::where('eleve_id', $eleveId)
            ->get()
            ->filter(function($test) use ($dateDebut, $dateFin) {
                // Créer une date à partir du mois et de l'année du test
                $testDate = \Carbon\Carbon::create($test->annee, $test->mois, 1);
                // Vérifier si cette date est dans la période
                return $testDate->between($dateDebut, $dateFin);
            });

        if ($tests->isEmpty()) {
            return null;
        }

        // Calculer la moyenne générale : Somme(note × coefficient) / Somme(coefficients)
        $sommeNoteCoefficient = 0;
        $sommeCoefficients = 0;

        foreach ($tests as $test) {
            $sommeNoteCoefficient += $test->note * $test->coefficient;
            $sommeCoefficients += $test->coefficient;
        }

        return $sommeCoefficients > 0 ? round($sommeNoteCoefficient / $sommeCoefficients, 2) : 0;
    }

    /**
     * Supprimer toutes les notes d'une matière pour un élève
     */
    public function supprimerNotesMatiere(Request $request, $eleveId, $matiereId)
    {
        // Vérifier les permissions
        if (!auth()->user()->hasPermission('notes.delete')) {
            return redirect()->back()->with('error', 'Vous n\'êtes pas autorisé à supprimer des notes.');
        }

        $eleve = Eleve::findOrFail($eleveId);
        $matiere = Matiere::findOrFail($matiereId);
        $periode = $request->input('periode', 'trimestre1');

        // Supprimer toutes les notes de cette matière pour cet élève
        $notesSupprimees = Note::where('eleve_id', $eleveId)
            ->where('matiere_id', $matiereId)
            ->where('periode', $periode)
            ->delete();

        if ($notesSupprimees > 0) {
            return redirect()->back()->with('success', "Les {$notesSupprimees} note(s) de la matière {$matiere->nom} ont été supprimées avec succès.");
        } else {
            return redirect()->back()->with('info', "Aucune note trouvée pour la matière {$matiere->nom} à supprimer.");
        }
    }

    /**
     * Convertit une période scolaire (table periodes_scolaires) en code utilisé dans notes.periode (trimestre1..3).
     * Le nom est prioritaire sur le champ ordre (souvent resté à 1 par défaut en base).
     */
    private function resolvePeriodeCodePourNotes(\App\Models\PeriodeScolaire $periode): string
    {
        $nom = strtolower(trim((string) ($periode->nom ?? '')));

        if (preg_match('/\b(trimestre|semestre)\s*3\b/u', $nom) || preg_match('/\b3\s*(?:er|ère|eme|ème)?\s*(trimestre|semestre)\b/u', $nom)) {
            return 'trimestre3';
        }
        if (preg_match('/\b(trimestre|semestre)\s*2\b/u', $nom) || preg_match('/\b2\s*(?:er|ère|eme|ème)?\s*(trimestre|semestre)\b/u', $nom)) {
            return 'trimestre2';
        }
        if (preg_match('/\b(trimestre|semestre)\s*1\b/u', $nom) || preg_match('/\b1\s*(?:er|ère|eme|ème)?\s*(trimestre|semestre)\b/u', $nom)) {
            return 'trimestre1';
        }

        $ordre = (int) ($periode->ordre ?? 0);
        if ($ordre >= 1 && $ordre <= 3) {
            return 'trimestre' . $ordre;
        }

        return 'trimestre1';
    }

    /**
     * Périodes du tableau statistique : 2 semestres (collège/lycée) ou 3 trimestres (primaire).
     */
    private function periodesPourTableauStatistique($anneeScolaire, bool $useSemestres)
    {
        if ($useSemestres) {
            return $this->ensurePeriodesSemestrielles($anneeScolaire);
        }

        return $this->ensurePeriodesTrimestrielles($anneeScolaire);
    }

    /**
     * S'assurer que les 2 semestres existent pour l'année scolaire.
     */
    private function ensurePeriodesSemestrielles($anneeScolaire)
    {
        if (!$anneeScolaire) {
            return collect();
        }

        $dateDebutAnnee = \Carbon\Carbon::parse($anneeScolaire->date_debut);
        $dateFinAnnee = \Carbon\Carbon::parse($anneeScolaire->date_fin);
        $milieu = $dateDebutAnnee->copy()->addDays((int) floor($dateDebutAnnee->diffInDays($dateFinAnnee) / 2));

        $semestre1Debut = $dateDebutAnnee->copy();
        $semestre1Fin = $milieu->copy();
        $semestre1Conseil = $semestre1Fin->copy()->addDays(5);

        $semestre2Debut = $semestre1Fin->copy()->addDay();
        $semestre2Fin = $dateFinAnnee->copy();
        $semestre2Conseil = $semestre2Fin->copy()->addDays(5);

        $periodesData = [
            [
                'nom' => 'Semestre 1',
                'date_debut' => $semestre1Debut->format('Y-m-d'),
                'date_fin' => $semestre1Fin->format('Y-m-d'),
                'date_conseil' => $semestre1Conseil->format('Y-m-d'),
                'couleur' => 'primary',
                'actif' => true,
                'ordre' => 1,
            ],
            [
                'nom' => 'Semestre 2',
                'date_debut' => $semestre2Debut->format('Y-m-d'),
                'date_fin' => $semestre2Fin->format('Y-m-d'),
                'date_conseil' => $semestre2Conseil->format('Y-m-d'),
                'couleur' => 'success',
                'actif' => true,
                'ordre' => 2,
            ],
        ];

        foreach ($periodesData as $periodeData) {
            \App\Models\PeriodeScolaire::updateOrCreate(
                ['nom' => $periodeData['nom']],
                $periodeData
            );
        }

        return \App\Models\PeriodeScolaire::whereIn('nom', ['Semestre 1', 'Semestre 2'])
            ->orderBy('ordre')
            ->get();
    }

    /**
     * S'assurer que les périodes trimestrielles existent pour l'année scolaire
     */
    private function ensurePeriodesTrimestrielles($anneeScolaire)
    {
        if (!$anneeScolaire) {
            return collect();
        }

        // Calculer les dates basées sur l'année scolaire
        $dateDebutAnnee = \Carbon\Carbon::parse($anneeScolaire->date_debut);
        $dateFinAnnee = \Carbon\Carbon::parse($anneeScolaire->date_fin);

        // Calculer les dates pour chaque trimestre
        // Trimestre 1 : Septembre - Décembre (environ 3 mois)
        $trimestre1Debut = $dateDebutAnnee->copy();
        $trimestre1Fin = $trimestre1Debut->copy()->addMonths(3)->subDay();
        $trimestre1Conseil = $trimestre1Fin->copy()->addDays(5);

        // Trimestre 2 : Janvier - Mars (environ 3 mois)
        $trimestre2Debut = $trimestre1Fin->copy()->addDay();
        $trimestre2Fin = $trimestre2Debut->copy()->addMonths(3)->subDay();
        $trimestre2Conseil = $trimestre2Fin->copy()->addDays(5);

        // Trimestre 3 : Avril - Juin (jusqu'à la fin de l'année)
        $trimestre3Debut = $trimestre2Fin->copy()->addDay();
        $trimestre3Fin = $dateFinAnnee->copy();
        $trimestre3Conseil = $trimestre3Fin->copy()->addDays(5);

        // Créer les périodes si elles n'existent pas
        $periodesData = [
            [
                'nom' => 'Trimestre 1',
                'date_debut' => $trimestre1Debut->format('Y-m-d'),
                'date_fin' => $trimestre1Fin->format('Y-m-d'),
                'date_conseil' => $trimestre1Conseil->format('Y-m-d'),
                'couleur' => 'primary',
                'actif' => true,
                'ordre' => 1,
            ],
            [
                'nom' => 'Trimestre 2',
                'date_debut' => $trimestre2Debut->format('Y-m-d'),
                'date_fin' => $trimestre2Fin->format('Y-m-d'),
                'date_conseil' => $trimestre2Conseil->format('Y-m-d'),
                'couleur' => 'success',
                'actif' => true,
                'ordre' => 2,
            ],
            [
                'nom' => 'Trimestre 3',
                'date_debut' => $trimestre3Debut->format('Y-m-d'),
                'date_fin' => $trimestre3Fin->format('Y-m-d'),
                'date_conseil' => $trimestre3Conseil->format('Y-m-d'),
                'couleur' => 'warning',
                'actif' => true,
                'ordre' => 3,
            ],
        ];

        // Toujours synchroniser nom + ordre + dates (évite ordre=1 partout si les lignes existaient déjà)
        foreach ($periodesData as $periodeData) {
            \App\Models\PeriodeScolaire::updateOrCreate(
                ['nom' => $periodeData['nom']],
                $periodeData
            );
        }

        return \App\Models\PeriodeScolaire::whereIn('nom', ['Trimestre 1', 'Trimestre 2', 'Trimestre 3'])
            ->orderBy('ordre')
            ->get();
    }
    
    /**
     * Pré-calculer notes, moyennes et rangs pour toute une classe (évite N+1).
     */
    private function preparerCacheBulletinsAnnuelsClasse($eleves, bool $isPrimaire): array
    {
        $periodes = $isPrimaire ? ['trimestre1', 'trimestre2', 'trimestre3'] : ['trimestre1', 'trimestre2'];
        $eleveIds = $eleves->pluck('id')->all();

        $notesParElevePeriode = [];
        $moyennesParElevePeriode = [];
        $moyennesAnnuellesParEleve = [];

        foreach ($eleveIds as $eleveId) {
            $notesParElevePeriode[$eleveId] = [];
            $moyennesParElevePeriode[$eleveId] = [];
        }

        if (!empty($eleveIds)) {
            $allNotes = Note::whereIn('eleve_id', $eleveIds)
                ->whereIn('periode', $periodes)
                ->with('matiere')
                ->get();

            foreach ($allNotes as $note) {
                $eleveId = $note->eleve_id;
                $periode = $note->periode;
                if (!isset($notesParElevePeriode[$eleveId][$periode])) {
                    $notesParElevePeriode[$eleveId][$periode] = collect();
                }
                $notesParElevePeriode[$eleveId][$periode]->push($note);
            }
        }

        foreach ($eleveIds as $eleveId) {
            foreach ($periodes as $periode) {
                $notes = $notesParElevePeriode[$eleveId][$periode] ?? collect();
                if ($notes->isEmpty()) {
                    continue;
                }
                $moyennesParElevePeriode[$eleveId][$periode] = Note::calculerMoyenneGeneraleDepuisCollection($notes);
            }

            $moyennesEleve = $moyennesParElevePeriode[$eleveId];
            $moyennesAnnuellesParEleve[$eleveId] = empty($moyennesEleve)
                ? 0
                : Note::calculerMoyenneGeneraleAnnuelle($moyennesEleve);
        }

        $rangsParPeriode = [];
        foreach ($periodes as $periode) {
            $lignes = [];
            foreach ($eleves as $eleve) {
                $lignes[] = [
                    'id' => $eleve->id,
                    'moyenne' => $moyennesParElevePeriode[$eleve->id][$periode] ?? 0,
                ];
            }
            $rangsParPeriode[$periode] = $this->assignerRangsClasse($lignes);
        }

        $lignesAnnuel = [];
        foreach ($eleves as $eleve) {
            $lignesAnnuel[] = [
                'id' => $eleve->id,
                'moyenne' => $moyennesAnnuellesParEleve[$eleve->id] ?? 0,
            ];
        }

        return [
            'periodes' => $periodes,
            'notesParElevePeriode' => $notesParElevePeriode,
            'moyennesParElevePeriode' => $moyennesParElevePeriode,
            'moyennesAnnuellesParEleve' => $moyennesAnnuellesParEleve,
            'rangsParPeriode' => $rangsParPeriode,
            'rangsAnnuel' => $this->assignerRangsClasse($lignesAnnuel),
        ];
    }

    /**
     * Attribuer les rangs à partir de moyennes triées (même logique que calculerRangPourListeResultat).
     */
    private function assignerRangsClasse(array $lignes): array
    {
        usort($lignes, function (array $a, array $b) {
            $cmp = $b['moyenne'] <=> $a['moyenne'];
            if ($cmp !== 0) {
                return $cmp;
            }
            return $a['id'] <=> $b['id'];
        });

        $rangs = [];
        foreach ($lignes as $index => $ligne) {
            $rangs[$ligne['id']] = $index + 1;
        }

        return $rangs;
    }

    /**
     * Préparer les données communes d'un bulletin annuel pour un élève.
     */
    private function preparerDonneesBulletinAnnuel(Eleve $eleve, array $periodes, ?array $cache = null): array
    {
        $notesParPeriode = [];
        $moyennesParPeriode = [];

        foreach ($periodes as $periode) {
            if ($cache !== null) {
                $notes = $cache['notesParElevePeriode'][$eleve->id][$periode] ?? collect();
                $moyennesParPeriode[$periode] = $cache['moyennesParElevePeriode'][$eleve->id][$periode] ?? 0;
            } else {
                $notes = $eleve->notes()
                    ->where('periode', $periode)
                    ->with('matiere')
                    ->get();

                $moyennesParPeriode[$periode] = Note::calculerMoyenneGenerale($eleve->id, $periode);
            }

            $notesParPeriode[$periode] = $notes;
        }

        $moyenneAnnuelle = $cache !== null
            ? ($cache['moyennesAnnuellesParEleve'][$eleve->id] ?? Note::calculerMoyenneGeneraleAnnuelle($moyennesParPeriode))
            : Note::calculerMoyenneGeneraleAnnuelle($moyennesParPeriode);

        return [
            'notesParPeriode' => $notesParPeriode,
            'moyennesParPeriode' => $moyennesParPeriode,
            'moyenneAnnuelle' => $moyenneAnnuelle,
            'moyennesAnnuellesParMatiere' => Note::construireMoyennesAnnuellesParMatiere($notesParPeriode, $periodes),
            'notesFinalesParMatiereParPeriode' => Note::construireNotesFinalesParMatiereParPeriode($notesParPeriode, $periodes),
        ];
    }

    /**
     * Générer le token de vérification pour un bulletin annuel.
     */
    private function genererTokenVerificationAnnuel(Eleve $eleve, int $classeId, int $anneeScolaireId, float $moyenneAnnuelle): array
    {
        $dataToHash = $eleve->id . '|' . $classeId . '|annuel|' . $anneeScolaireId . '|' . number_format($moyenneAnnuelle, 2);
        $verificationHash = hash_hmac('sha256', $dataToHash, config('app.key'));
        $token = base64_encode(json_encode([
            'e' => $eleve->id,
            'c' => $classeId,
            'p' => 'annuel',
            'a' => $anneeScolaireId,
            'h' => $verificationHash,
        ]));
        $verificationUrl = url('/notes/bulletin/verifier/' . $token);

        return compact('token', 'verificationUrl');
    }

    /**
     * Afficher le bulletin annuel d'un élève
     */
    public function bulletinAnnuel($eleveId)
    {
        // Charger la classe de l'élève (le champ 'niveau' est une colonne, pas une relation)
        $eleve = Eleve::with(['utilisateur', 'classe', 'notes.matiere'])->findOrFail($eleveId);
        $anneeScolaireActive = \App\Models\AnneeScolaire::anneeActive();
        
        // Partager les couleurs avec la vue
        View::share('couleurs', [
            'general' => \App\Models\CouleurParametre::getCouleursParCategorie('general'),
            'bulletin' => \App\Models\CouleurParametre::getCouleursParCategorie('bulletin'),
            'resultat' => \App\Models\CouleurParametre::getCouleursParCategorie('resultat'),
            'document' => \App\Models\CouleurParametre::getCouleursParCategorie('document'),
        ]);
        
        if (!$anneeScolaireActive) {
            return redirect()->back()->with('error', 'Aucune année scolaire active trouvée.');
        }
        
        $classe = $eleve->classe;
        $isPrimaire = $classe->isPrimaire();
        $periodes = $isPrimaire ? ['trimestre1', 'trimestre2', 'trimestre3'] : ['trimestre1', 'trimestre2'];

        $donneesAnnuelles = $this->preparerDonneesBulletinAnnuel($eleve, $periodes);
        $notesParPeriode = $donneesAnnuelles['notesParPeriode'];
        $moyennesParPeriode = $donneesAnnuelles['moyennesParPeriode'];
        $moyenneAnnuelle = $donneesAnnuelles['moyenneAnnuelle'];
        $moyennesAnnuellesParMatiere = $donneesAnnuelles['moyennesAnnuellesParMatiere'];
        $notesFinalesParMatiereParPeriode = $donneesAnnuelles['notesFinalesParMatiereParPeriode'];

        $rangAnnuel = $this->calculerRangAnnuel($eleve->id, $classe->id, $anneeScolaireActive->id);
        $verification = $this->genererTokenVerificationAnnuel($eleve, $classe->id, $anneeScolaireActive->id, $moyenneAnnuelle);
        $token = $verification['token'];
        $verificationUrl = $verification['verificationUrl'];
        
        return view('notes.bulletin-annuel', compact(
            'eleve', 
            'classe', 
            'isPrimaire', 
            'periodes', 
            'notesParPeriode', 
            'moyennesParPeriode', 
            'moyenneAnnuelle',
            'moyennesAnnuellesParMatiere',
            'notesFinalesParMatiereParPeriode',
            'rangAnnuel', 
            'verificationUrl', 
            'token'
        ));
    }
    
    /**
     * Afficher le bulletin annuel formaté d'un élève (style bulletin trimestriel)
     */
    public function bulletinAnnuelFormate($eleveId)
    {
        // Charger la classe simplement (le champ 'niveau' est une colonne, pas une relation)
        $eleve = Eleve::with(['utilisateur', 'classe', 'notes.matiere'])->findOrFail($eleveId);
        $anneeScolaireActive = \App\Models\AnneeScolaire::anneeActive();
        
        if (!$anneeScolaireActive) {
            return redirect()->back()->with('error', 'Aucune année scolaire active trouvée.');
        }
        
        $classe = $eleve->classe;
        $isPrimaire = $classe->isPrimaire();
        $periodes = $isPrimaire ? ['trimestre1', 'trimestre2', 'trimestre3'] : ['trimestre1', 'trimestre2'];

        $donneesAnnuelles = $this->preparerDonneesBulletinAnnuel($eleve, $periodes);
        $notesParPeriode = $donneesAnnuelles['notesParPeriode'];
        $moyennesParPeriode = $donneesAnnuelles['moyennesParPeriode'];
        $moyenneAnnuelle = $donneesAnnuelles['moyenneAnnuelle'];

        $rangAnnuel = $this->calculerRangAnnuel($eleve->id, $classe->id, $anneeScolaireActive->id);
        $verification = $this->genererTokenVerificationAnnuel($eleve, $classe->id, $anneeScolaireActive->id, $moyenneAnnuelle);
        $token = $verification['token'];
        $verificationUrl = $verification['verificationUrl'];
        
        return view('notes.bulletin-annuel-formate', compact(
            'eleve', 
            'classe', 
            'isPrimaire', 
            'periodes', 
            'notesParPeriode', 
            'moyennesParPeriode', 
            'moyenneAnnuelle', 
            'rangAnnuel', 
            'verificationUrl', 
            'token',
            'anneeScolaireActive'
        ));
    }
    
    /**
     * Afficher la liste des bulletins annuels formatés pour une classe
     */
    public function bulletinsAnnuelsFormates(Request $request, $classeId)
    {
        $classe = Classe::with(['eleves.utilisateur'])->findOrFail($classeId);
        $anneeScolaireActive = \App\Models\AnneeScolaire::anneeActive();
        
        if (!$anneeScolaireActive) {
            return redirect()->back()->with('error', 'Aucune année scolaire active trouvée.');
        }
        
        // Partager les couleurs avec la vue
        View::share('couleurs', [
            'general' => \App\Models\CouleurParametre::getCouleursParCategorie('general'),
            'bulletin' => \App\Models\CouleurParametre::getCouleursParCategorie('bulletin'),
            'resultat' => \App\Models\CouleurParametre::getCouleursParCategorie('resultat'),
            'document' => \App\Models\CouleurParametre::getCouleursParCategorie('document'),
        ]);
        
        // Filtrer les élèves par année scolaire active
        $elevesClasse = Eleve::where('classe_id', $classeId)
            ->where('annee_scolaire_id', $anneeScolaireActive->id)
            ->with('utilisateur')
            ->orderBy('id')
            ->get();

        $effectifClasse = $elevesClasse->count();
        $eleves = $elevesClasse;

        // Optionnel: afficher un seul bulletin d'élève si ?eleve={id}
        $eleveId = $request->query('eleve');
        if (!empty($eleveId)) {
            $eleves = $eleves->where('id', (int) $eleveId)->values();
        }
        
        $classe->setRelation('eleves', $eleves);
        
        // Préparer les bulletins pour chaque élève
        $bulletins = [];
        $isPrimaire = $classe->isPrimaire();
        $cache = $this->preparerCacheBulletinsAnnuelsClasse($elevesClasse, $isPrimaire);
        
        foreach ($eleves as $eleve) {
            $periodesDisponibles = array_keys($cache['notesParElevePeriode'][$eleve->id] ?? []);

            if (empty($periodesDisponibles)) {
                continue;
            }
            
            $donneesAnnuelles = $this->preparerDonneesBulletinAnnuel($eleve, $periodesDisponibles, $cache);
            $notesParPeriode = $donneesAnnuelles['notesParPeriode'];
            $moyennesParPeriode = $donneesAnnuelles['moyennesParPeriode'];
            $moyenneAnnuelle = $donneesAnnuelles['moyenneAnnuelle'];
            $moyennesAnnuellesParMatiere = $donneesAnnuelles['moyennesAnnuellesParMatiere'];
            $notesFinalesParMatiereParPeriode = $donneesAnnuelles['notesFinalesParMatiereParPeriode'];
            
            $rangAnnuel = $cache['rangsAnnuel'][$eleve->id] ?? 1;

            $rangsParPeriode = [];
            foreach ($periodesDisponibles as $periode) {
                $rangsParPeriode[$periode] = $cache['rangsParPeriode'][$periode][$eleve->id] ?? 1;
            }
            
            $verification = $this->genererTokenVerificationAnnuel($eleve, $classe->id, $anneeScolaireActive->id, $moyenneAnnuelle);
            $token = $verification['token'];
            $verificationUrl = $verification['verificationUrl'];
            
            $bulletins[] = [
                'eleve' => $eleve,
                'periodes' => $periodesDisponibles,
                'notesParPeriode' => $notesParPeriode,
                'moyennesParPeriode' => $moyennesParPeriode,
                'moyenneAnnuelle' => $moyenneAnnuelle,
                'moyennesAnnuellesParMatiere' => $moyennesAnnuellesParMatiere,
                'notesFinalesParMatiereParPeriode' => $notesFinalesParMatiereParPeriode,
                'rang' => $rangAnnuel,
                'rangsParPeriode' => $rangsParPeriode,
                'token' => $token,
                'verification_url' => $verificationUrl
            ];
        }
        
        // Trier les bulletins par rang
        usort($bulletins, function($a, $b) {
            return $a['rang'] - $b['rang'];
        });
        
        return view('notes.bulletins-annuels-classe', compact('classe', 'bulletins', 'anneeScolaireActive', 'effectifClasse'));
    }
    
    /**
     * Calculer le rang annuel d'un élève (même logique de tri que les rangs trimestriels).
     */
    private function calculerRangAnnuel(int $eleveId, int $classeId, ?int $anneeScolaireId): int
    {
        $query = Eleve::where('classe_id', $classeId);
        if ($anneeScolaireId) {
            $query->where('annee_scolaire_id', $anneeScolaireId);
        }
        $eleves = $query->orderBy('id')->get();

        $lignes = [];
        foreach ($eleves as $eleve) {
            $periodesDisponibles = [];
            foreach (['trimestre1', 'trimestre2', 'trimestre3'] as $periode) {
                if ($eleve->notes()->where('periode', $periode)->exists()) {
                    $periodesDisponibles[] = $periode;
                }
            }

            $moyennesPeriode = [];
            foreach ($periodesDisponibles as $periode) {
                $moyennesPeriode[$periode] = Note::calculerMoyenneGenerale($eleve->id, $periode);
            }

            $lignes[] = [
                'id' => $eleve->id,
                'moyenne' => empty($moyennesPeriode) ? 0 : Note::calculerMoyenneGeneraleAnnuelle($moyennesPeriode),
            ];
        }

        usort($lignes, function (array $a, array $b) {
            $cmp = $b['moyenne'] <=> $a['moyenne'];
            if ($cmp !== 0) {
                return $cmp;
            }
            return $a['id'] <=> $b['id'];
        });

        foreach ($lignes as $index => $ligne) {
            if ((int) $ligne['id'] === $eleveId) {
                return $index + 1;
            }
        }

        return max(1, count($lignes));
    }
    
    /**
     * Générer les bulletins annuels de la classe en PDF
     */
    public function bulletinsAnnuelPdf(Request $request, $classeId)
    {
        set_time_limit(180);

        $anneeScolaireActive = \App\Models\AnneeScolaire::anneeActive();
        if (!$anneeScolaireActive) {
            return redirect()->back()->with('error', 'Aucune année scolaire active trouvée.');
        }
        
        $classe = Classe::with(['eleves' => function($query) use ($anneeScolaireActive) {
            $query->where('annee_scolaire_id', $anneeScolaireActive->id);
        }, 'eleves.utilisateur', 'eleves.notes' => function($q) {
            $q->with('matiere');
        }])->findOrFail($classeId);
        
        $elevesActifs = $classe->eleves->filter(function($eleve) use ($anneeScolaireActive) {
            return $eleve->annee_scolaire_id == $anneeScolaireActive->id;
        })->sortBy('id')->values();

        $isPrimaire = $classe->isPrimaire();
        $periodes = $isPrimaire ? ['trimestre1', 'trimestre2', 'trimestre3'] : ['trimestre1', 'trimestre2'];
        $cache = $this->preparerCacheBulletinsAnnuelsClasse($elevesActifs, $isPrimaire);
        
        $bulletins = [];
        foreach ($elevesActifs as $eleve) {
            $donneesAnnuelles = $this->preparerDonneesBulletinAnnuel($eleve, $periodes, $cache);
            $notesParPeriode = $donneesAnnuelles['notesParPeriode'];
            $moyennesParPeriode = $donneesAnnuelles['moyennesParPeriode'];
            $moyenneAnnuelle = $donneesAnnuelles['moyenneAnnuelle'];
            $moyennesAnnuellesParMatiere = $donneesAnnuelles['moyennesAnnuellesParMatiere'];
            $notesFinalesParMatiereParPeriode = $donneesAnnuelles['notesFinalesParMatiereParPeriode'];

            $rangAnnuel = $cache['rangsAnnuel'][$eleve->id] ?? 1;
            $verification = $this->genererTokenVerificationAnnuel($eleve, $classe->id, $anneeScolaireActive->id, $moyenneAnnuelle);
            
            $bulletins[] = [
                'eleve' => $eleve,
                'classe' => $classe,
                'isPrimaire' => $isPrimaire,
                'periodes' => $periodes,
                'notesParPeriode' => $notesParPeriode,
                'moyennesParPeriode' => $moyennesParPeriode,
                'moyenneAnnuelle' => $moyenneAnnuelle,
                'moyennesAnnuellesParMatiere' => $moyennesAnnuellesParMatiere,
                'notesFinalesParMatiereParPeriode' => $notesFinalesParMatiereParPeriode,
                'rangAnnuel' => $rangAnnuel,
                'verificationUrl' => $verification['verificationUrl'],
                'token' => $verification['token']
            ];
        }
        
        usort($bulletins, function($a, $b) {
            if ($a['rangAnnuel'] != $b['rangAnnuel']) return $a['rangAnnuel'] <=> $b['rangAnnuel'];
            return $b['moyenneAnnuelle'] <=> $a['moyenneAnnuelle'];
        });
        
        $data = [
            'classe' => $classe,
            'anneeScolaire' => $anneeScolaireActive,
            'bulletins' => $bulletins,
            'dateGeneration' => now()->format('d/m/Y H:i')
        ];
        
        $pdf = \PDF::loadView('notes.bulletins-annuel-pdf', $data);
        $pdf->setPaper('a4', 'landscape');
        
        $filename = 'bulletins_annuels_' . str_replace(' ', '_', $classe->nom) . '_' . date('Y-m-d_H-i') . '.pdf';
        
        return $pdf->download($filename);
    }

    /**
     * Afficher la page d'accueil des résultats annuels
     */
    public function annuelIndex()
    {
        // Vérifier les permissions
        if (!auth()->user()->hasPermission('notes.view')) {
            return redirect()->back()->with('error', 'Vous n\'êtes pas autorisé, veuillez contacter l\'administrateur.');
        }

        // Récupérer l'année scolaire active
        $anneeScolaireActive = \App\Models\AnneeScolaire::where('active', true)->first();

        if (!$anneeScolaireActive) {
            return redirect()->back()->with('error', 'Aucune année scolaire active trouvée.');
        }

        // Récupérer les classes pour l'année scolaire active
        $user = auth()->user();
        
        if ($user->isTeacher()) {
            // Pour les enseignants, uniquement les classes qu'ils enseignent
            $enseignant = $user->enseignant;
            $classes = Classe::query()
            ->visiblesPourUtilisateur()
            ->whereHas('emploisTemps', function($query) use ($enseignant) {
                $query->where('enseignant_id', $enseignant->id)->actif()->pourAnneeActive();
            })
            ->whereHas('eleves', function($query) use ($anneeScolaireActive) {
                $query->where('annee_scolaire_id', $anneeScolaireActive->id);
            })
            ->with(['eleves' => function($query) use ($anneeScolaireActive) {
                $query->where('annee_scolaire_id', $anneeScolaireActive->id);
            }])
            ->orderBy('nom')
            ->get();
        } else {
            $classes = Classe::query()
            ->visiblesPourUtilisateur()
            ->whereHas('eleves', function($query) use ($anneeScolaireActive) {
                $query->where('annee_scolaire_id', $anneeScolaireActive->id);
            })
            ->with(['eleves' => function($query) use ($anneeScolaireActive) {
                $query->where('annee_scolaire_id', $anneeScolaireActive->id);
            }])
            ->orderBy('nom')
            ->get();
        }

        return view('notes.annuel.index', compact('classes', 'anneeScolaireActive'));
    }

    /**
     * Afficher les résultats annuels d'une classe
     */
    public function annuelResultats(Request $request, Classe $classe)
    {
        // Vérifier les permissions
        if (!auth()->user()->hasPermission('notes.view')) {
            return redirect()->back()->with('error', 'Vous n\'êtes pas autorisé, veuillez contacter l\'administrateur.');
        }

        // Vérifier l'accès à la classe pour les enseignants
        $user = auth()->user();
        if ($user->isTeacher()) {
            $enseignant = $user->enseignant;
            $hasAccess = $classe->emploisTemps()->where('enseignant_id', $enseignant->id)->actif()->pourAnneeActive()->exists();
                
            if (!$hasAccess) {
                return redirect()->back()->with('error', 'Vous n\'avez pas accès à cette classe.');
            }
        }

        // Récupérer l'année scolaire active
        $anneeScolaireActive = \App\Models\AnneeScolaire::anneeActive();

        if (!$anneeScolaireActive) {
            return redirect()->back()->with('error', 'Aucune année scolaire active trouvée.');
        }

        // Récupérer les élèves de la classe pour l'année scolaire active
        $eleves = $classe->eleves()
            ->where('annee_scolaire_id', $anneeScolaireActive->id)
            ->with('utilisateur')
            ->get();

        if ($eleves->isEmpty()) {
            return redirect()->route('notes.annuel.index')
                ->with('error', 'Aucun élève inscrit pour cette classe sur l\'année scolaire active.');
        }

        // Déterminer les périodes selon le niveau de la classe
        $isPrimaire = $classe->isPrimaire();
        $periodes = $isPrimaire ? ['trimestre1', 'trimestre2', 'trimestre3'] : ['trimestre1', 'trimestre2'];
        
        // Calculer les résultats annuels pour chaque élève (UTILISER LES MÊMES DONNÉES QUE LE BULLETIN)
        $resultats = [];
        
        foreach ($eleves as $eleve) {
            // Utiliser la MÊME méthode que le bulletin annuel pour garantir l'identité des données
            $donneesAnnuelles = $this->preparerDonneesBulletinAnnuel($eleve, $periodes);
            
            $moyenneT1 = $donneesAnnuelles['moyennesParPeriode']['trimestre1'] ?? null;
            $moyenneT2 = $donneesAnnuelles['moyennesParPeriode']['trimestre2'] ?? null;
            $moyenneT3 = $isPrimaire ? ($donneesAnnuelles['moyennesParPeriode']['trimestre3'] ?? null) : null;
            $moyenneAnnuelle = $donneesAnnuelles['moyenneAnnuelle'] ?? null;

            $resultats[] = [
                'eleve' => $eleve,
                'matricule' => $eleve->numero_etudiant,
                'moyenneT1' => $moyenneT1,
                'moyenneT2' => $moyenneT2,
                'moyenneT3' => $moyenneT3,
                'moyenneAnnuelle' => $moyenneAnnuelle
            ];
        }

        // Calculer le rang pour chaque trimestre
        // Rang Trimestre 1
        $resultatsT1 = collect($resultats)->filter(fn($r) => $r['moyenneT1'] !== null)->sortByDesc('moyenneT1')->values();
        $rang = 1;
        foreach ($resultatsT1 as $key => $result) {
            $eleveId = $result['eleve']->id;
            $index = collect($resultats)->search(fn($r) => $r['eleve']->id === $eleveId);
            if ($index !== false) {
                $resultats[$index]['rangT1'] = $rang++;
            }
        }

        // Rang Trimestre 2
        $resultatsT2 = collect($resultats)->filter(fn($r) => $r['moyenneT2'] !== null)->sortByDesc('moyenneT2')->values();
        $rang = 1;
        foreach ($resultatsT2 as $key => $result) {
            $eleveId = $result['eleve']->id;
            $index = collect($resultats)->search(fn($r) => $r['eleve']->id === $eleveId);
            if ($index !== false) {
                $resultats[$index]['rangT2'] = $rang++;
            }
        }

        // Rang Trimestre 3 (seulement pour primaire)
        if ($isPrimaire) {
            $resultatsT3 = collect($resultats)->filter(fn($r) => $r['moyenneT3'] !== null)->sortByDesc('moyenneT3')->values();
            $rang = 1;
            foreach ($resultatsT3 as $key => $result) {
                $eleveId = $result['eleve']->id;
                $index = collect($resultats)->search(fn($r) => $r['eleve']->id === $eleveId);
                if ($index !== false) {
                    $resultats[$index]['rangT3'] = $rang++;
                }
            }
        }

        // Rang Annuel (basé sur la moyenne annuelle)
        $resultatsAnnuels = collect($resultats)->filter(fn($r) => $r['moyenneAnnuelle'] !== null)->sortByDesc('moyenneAnnuelle')->values();
        $rang = 1;
        foreach ($resultatsAnnuels as $key => $result) {
            $eleveId = $result['eleve']->id;
            $index = collect($resultats)->search(fn($r) => $r['eleve']->id === $eleveId);
            if ($index !== false) {
                $resultats[$index]['rangAnnuel'] = $rang++;
            }
        }

        // Trier par rang annuel
        usort($resultats, function($a, $b) {
            $rangA = $a['rangAnnuel'] ?? 999;
            $rangB = $b['rangAnnuel'] ?? 999;
            return $rangA <=> $rangB;
        });

        return view('notes.annuel.resultats', compact('classe', 'resultats', 'anneeScolaireActive', 'isPrimaire'));
    }

    /**
     * Imprimer le détail des notes annuelles d'une classe
     */
    public function annuelDetailNotesImprimer(Request $request, Classe $classe)
    {
        // Vérifier les permissions
        if (!auth()->user()->hasPermission('notes.view')) {
            return redirect()->back()->with('error', 'Vous n\'êtes pas autorisé, veuillez contacter l\'administrateur.');
        }

        // Vérifier l'accès à la classe pour les enseignants
        $user = auth()->user();
        if ($user->isTeacher()) {
            $enseignant = $user->enseignant;
            $hasAccess = $classe->emploisTemps()->where('enseignant_id', $enseignant->id)->actif()->pourAnneeActive()->exists();
                
            if (!$hasAccess) {
                return redirect()->back()->with('error', 'Vous n\'avez pas accès à cette classe.');
            }
        }

        // Récupérer l'année scolaire active
        $anneeScolaireActive = \App\Models\AnneeScolaire::where('active', true)->first();

        if (!$anneeScolaireActive) {
            return redirect()->back()->with('error', 'Aucune année scolaire active trouvée.');
        }

        // Récupérer les élèves de la classe
        $eleves = $classe->eleves()
            ->where('annee_scolaire_id', $anneeScolaireActive->id)
            ->with('utilisateur')
            ->orderBy('numero_etudiant')
            ->get();

        // Récupérer toutes les matières enseignées dans la classe
        $matieres = $classe->emploisTemps()
            ->with('matiere')
            ->get()
            ->pluck('matiere')
            ->unique('id')
            ->sortBy('nom');

        // Préparer les données pour chaque élève (UTILISER LES MÊMES DONNÉES QUE LE BULLETIN)
        $detailNotes = [];
        $periodes = ['trimestre1', 'trimestre2', 'trimestre3'];
        
        foreach ($eleves as $eleve) {
            // Utiliser la MÊME méthode que le bulletin annuel pour garantir l'identité des données
            $donneesAnnuelles = $this->preparerDonneesBulletinAnnuel($eleve, $periodes);
            
            $moyennesAnnuellesParMatiere = $donneesAnnuelles['moyennesAnnuellesParMatiere'];
            $notesFinalesParMatiereParPeriode = $donneesAnnuelles['notesFinalesParMatiereParPeriode'];
            
            $notesParMatiere = [];
            foreach ($matieres as $matiere) {
                $moyenneAnnuelle = $moyennesAnnuellesParMatiere[$matiere->id] ?? null;
                
                // Récupérer le coefficient depuis les notes (comme dans le bulletin)
                $coefficient = null;
                foreach ($periodes as $periode) {
                    if (isset($donneesAnnuelles['notesParPeriode'][$periode])) {
                        $notePeriode = $donneesAnnuelles['notesParPeriode'][$periode]->where('matiere_id', $matiere->id)->first();
                        if ($notePeriode && $notePeriode->coefficient) {
                            $coefficient = $notePeriode->coefficient;
                            break;
                        }
                    }
                }
                
                // Si pas de coefficient trouvé dans les notes, utiliser celui de la matière
                if (!$coefficient) {
                    $coefficient = $matiere->coefficient ?? 1;
                }
                
                $notesParMatiere[] = [
                    'matiere' => $matiere->nom,
                    'coefficient' => $coefficient,
                    'moyenne_annuelle' => $moyenneAnnuelle
                ];
            }

            $detailNotes[] = [
                'eleve' => $eleve,
                'matricule' => $eleve->numero_etudiant,
                'notes' => $notesParMatiere
            ];
        }

        return view('notes.annuel.detail-notes-imprimer', compact('classe', 'detailNotes', 'anneeScolaireActive', 'matieres'));
    }

    /**
     * Télécharger PDF des résultats annuels d'une classe
     */
    public function annuelResultatsPdf(Request $request, Classe $classe)
    {
        // Vérifier les permissions
        if (!auth()->user()->hasPermission('notes.view')) {
            return redirect()->back()->with('error', 'Vous n\'êtes pas autorisé, veuillez contacter l\'administrateur.');
        }

        // Vérifier l'accès à la classe pour les enseignants
        $user = auth()->user();
        if ($user->isTeacher()) {
            $enseignant = $user->enseignant;
            $hasAccess = $classe->emploisTemps()->where('enseignant_id', $enseignant->id)->actif()->pourAnneeActive()->exists();
                
            if (!$hasAccess) {
                return redirect()->back()->with('error', 'Vous n\'avez pas accès à cette classe.');
            }
        }

        // Récupérer l'année scolaire active
        $anneeScolaireActive = \App\Models\AnneeScolaire::where('active', true)->first();

        if (!$anneeScolaireActive) {
            return redirect()->back()->with('error', 'Aucune année scolaire active trouvée.');
        }

        // Récupérer les élèves de la classe pour l'année scolaire active
        $eleves = $classe->eleves()
            ->where('annee_scolaire_id', $anneeScolaireActive->id)
            ->with('utilisateur')
            ->get();

        // Déterminer les périodes selon le niveau de la classe
        $isPrimaire = $classe->isPrimaire();
        $periodes = $isPrimaire ? ['trimestre1', 'trimestre2', 'trimestre3'] : ['trimestre1', 'trimestre2'];

        // Calculer les résultats (même code que annuelResultats)
        $resultats = [];
        
        foreach ($eleves as $eleve) {
            $donneesAnnuelles = $this->preparerDonneesBulletinAnnuel($eleve, $periodes);
            
            $moyenneT1 = $donneesAnnuelles['moyennesParPeriode']['trimestre1'] ?? null;
            $moyenneT2 = $donneesAnnuelles['moyennesParPeriode']['trimestre2'] ?? null;
            $moyenneT3 = $isPrimaire ? ($donneesAnnuelles['moyennesParPeriode']['trimestre3'] ?? null) : null;
            $moyenneAnnuelle = $donneesAnnuelles['moyenneAnnuelle'] ?? null;

            $resultats[] = [
                'eleve' => $eleve,
                'matricule' => $eleve->numero_etudiant,
                'moyenneT1' => $moyenneT1,
                'moyenneT2' => $moyenneT2,
                'moyenneT3' => $moyenneT3,
                'moyenneAnnuelle' => $moyenneAnnuelle
            ];
        }

        // Calculer les rangs (même code que annuelResultats)
        $resultatsT1 = collect($resultats)->filter(fn($r) => $r['moyenneT1'] !== null)->sortByDesc('moyenneT1')->values();
        $rang = 1;
        foreach ($resultatsT1 as $key => $result) {
            $eleveId = $result['eleve']->id;
            $index = collect($resultats)->search(fn($r) => $r['eleve']->id === $eleveId);
            if ($index !== false) {
                $resultats[$index]['rangT1'] = $rang++;
            }
        }

        $resultatsT2 = collect($resultats)->filter(fn($r) => $r['moyenneT2'] !== null)->sortByDesc('moyenneT2')->values();
        $rang = 1;
        foreach ($resultatsT2 as $key => $result) {
            $eleveId = $result['eleve']->id;
            $index = collect($resultats)->search(fn($r) => $r['eleve']->id === $eleveId);
            if ($index !== false) {
                $resultats[$index]['rangT2'] = $rang++;
            }
        }

        // Rang Trimestre 3 (seulement pour primaire)
        if ($isPrimaire) {
            $resultatsT3 = collect($resultats)->filter(fn($r) => $r['moyenneT3'] !== null)->sortByDesc('moyenneT3')->values();
            $rang = 1;
            foreach ($resultatsT3 as $key => $result) {
                $eleveId = $result['eleve']->id;
                $index = collect($resultats)->search(fn($r) => $r['eleve']->id === $eleveId);
                if ($index !== false) {
                    $resultats[$index]['rangT3'] = $rang++;
                }
            }
        }

        $resultatsAnnuels = collect($resultats)->filter(fn($r) => $r['moyenneAnnuelle'] !== null)->sortByDesc('moyenneAnnuelle')->values();
        $rang = 1;
        foreach ($resultatsAnnuels as $key => $result) {
            $eleveId = $result['eleve']->id;
            $index = collect($resultats)->search(fn($r) => $r['eleve']->id === $eleveId);
            if ($index !== false) {
                $resultats[$index]['rangAnnuel'] = $rang++;
            }
        }

        usort($resultats, function($a, $b) {
            $rangA = $a['rangAnnuel'] ?? 999;
            $rangB = $b['rangAnnuel'] ?? 999;
            return $rangA <=> $rangB;
        });
        
        // Générer le PDF avec la vue dédiée au PDF
        $pdf = \PDF::loadView('notes.annuel.resultats-pdf', compact('classe', 'resultats', 'anneeScolaireActive', 'isPrimaire'));
        
        $pdf->setPaper('A4', 'landscape');
        
        // Nettoyer le nom de la classe pour le nom de fichier (enlever les caractères interdits)
        $nomClasseClean = str_replace(['/', '\\', ' '], '_', $classe->nom);
        $filename = 'resultats_annuels_' . $nomClasseClean . '_' . date('Y-m-d') . '.pdf';
        
        return $pdf->download($filename);
    }

    /**
     * Télécharger PDF du détail des notes annuelles
     */
    public function annuelDetailNotesPdf(Request $request, Classe $classe)
    {
        // Vérifier les permissions
        if (!auth()->user()->hasPermission('notes.view')) {
            return redirect()->back()->with('error', 'Vous n\'êtes pas autorisé, veuillez contacter l\'administrateur.');
        }

        // Vérifier l'accès à la classe pour les enseignants
        $user = auth()->user();
        if ($user->isTeacher()) {
            $enseignant = $user->enseignant;
            $hasAccess = $classe->emploisTemps()->where('enseignant_id', $enseignant->id)->actif()->pourAnneeActive()->exists();
                
            if (!$hasAccess) {
                return redirect()->back()->with('error', 'Vous n\'avez pas accès à cette classe.');
            }
        }

        // Récupérer l'année scolaire active
        $anneeScolaireActive = \App\Models\AnneeScolaire::where('active', true)->first();

        if (!$anneeScolaireActive) {
            return redirect()->back()->with('error', 'Aucune année scolaire active trouvée.');
        }

        // Récupérer les élèves de la classe
        $eleves = $classe->eleves()
            ->where('annee_scolaire_id', $anneeScolaireActive->id)
            ->with('utilisateur')
            ->orderBy('numero_etudiant')
            ->get();

        // Récupérer toutes les matières enseignées dans la classe
        $matieres = $classe->emploisTemps()
            ->with('matiere')
            ->get()
            ->pluck('matiere')
            ->unique('id')
            ->sortBy('nom');

        // Préparer les données (même code que annuelDetailNotesImprimer)
        $detailNotes = [];
        $periodes = ['trimestre1', 'trimestre2', 'trimestre3'];
        
        foreach ($eleves as $eleve) {
            $donneesAnnuelles = $this->preparerDonneesBulletinAnnuel($eleve, $periodes);
            
            $moyennesAnnuellesParMatiere = $donneesAnnuelles['moyennesAnnuellesParMatiere'];
            $notesFinalesParMatiereParPeriode = $donneesAnnuelles['notesFinalesParMatiereParPeriode'];
            
            $notesParMatiere = [];
            foreach ($matieres as $matiere) {
                $moyenneAnnuelle = $moyennesAnnuellesParMatiere[$matiere->id] ?? null;
                
                $coefficient = null;
                foreach ($periodes as $periode) {
                    if (isset($donneesAnnuelles['notesParPeriode'][$periode])) {
                        $notePeriode = $donneesAnnuelles['notesParPeriode'][$periode]->where('matiere_id', $matiere->id)->first();
                        if ($notePeriode && $notePeriode->coefficient) {
                            $coefficient = $notePeriode->coefficient;
                            break;
                        }
                    }
                }
                
                if (!$coefficient) {
                    $coefficient = $matiere->coefficient ?? 1;
                }
                
                $notesParMatiere[] = [
                    'matiere' => $matiere->nom,
                    'coefficient' => $coefficient,
                    'moyenne_annuelle' => $moyenneAnnuelle
                ];
            }

            $detailNotes[] = [
                'eleve' => $eleve,
                'matricule' => $eleve->numero_etudiant,
                'notes' => $notesParMatiere
            ];
        }
        
        // Générer le PDF avec la même vue (optimisée pour impression/PDF)
        $pdf = \PDF::loadView('notes.annuel.detail-notes-imprimer', compact('classe', 'detailNotes', 'anneeScolaireActive', 'matieres'));
        
        $pdf->setPaper('A4', 'landscape');
        
        // Nettoyer le nom de la classe pour le nom de fichier (enlever les caractères interdits)
        $nomClasseClean = str_replace(['/', '\\', ' '], '_', $classe->nom);
        $filename = 'detail_notes_annuelles_' . $nomClasseClean . '_' . date('Y-m-d') . '.pdf';
        
        return $pdf->download($filename);
    }

    /**
     * Générer les satisfécits pour les 5 premiers élèves de la classe
     */
    public function annuelSatisfecit(Request $request, Classe $classe)
    {
        // Vérifier les permissions
        if (!auth()->user()->hasPermission('notes.view')) {
            return redirect()->back()->with('error', 'Vous n\'êtes pas autorisé, veuillez contacter l\'administrateur.');
        }

        // Vérifier l'accès à la classe pour les enseignants
        $user = auth()->user();
        if ($user->isTeacher()) {
            $enseignant = $user->enseignant;
            $hasAccess = $classe->emploisTemps()->where('enseignant_id', $enseignant->id)->actif()->pourAnneeActive()->exists();
                
            if (!$hasAccess) {
                return redirect()->back()->with('error', 'Vous n\'avez pas accès à cette classe.');
            }
        }

        // Récupérer l'année scolaire active
        $anneeScolaireActive = \App\Models\AnneeScolaire::where('active', true)->first();

        if (!$anneeScolaireActive) {
            return redirect()->back()->with('error', 'Aucune année scolaire active trouvée.');
        }

        // Récupérer les élèves de la classe pour l'année scolaire active
        $eleves = $classe->eleves()
            ->where('annee_scolaire_id', $anneeScolaireActive->id)
            ->with('utilisateur')
            ->get();

        // Déterminer les périodes selon le niveau de la classe
        $isPrimaire = $classe->isPrimaire();
        $periodes = $isPrimaire ? ['trimestre1', 'trimestre2', 'trimestre3'] : ['trimestre1', 'trimestre2'];

        // Calculer les résultats annuels pour chaque élève
        $resultats = [];
        
        foreach ($eleves as $eleve) {
            $donneesAnnuelles = $this->preparerDonneesBulletinAnnuel($eleve, $periodes);
            $moyenneAnnuelle = $donneesAnnuelles['moyenneAnnuelle'] ?? null;

            if ($moyenneAnnuelle !== null) {
                $resultats[] = [
                    'eleve' => $eleve,
                    'moyenneAnnuelle' => $moyenneAnnuelle
                ];
            }
        }

        // Trier par moyenne décroissante et prendre les 5 premiers
        usort($resultats, function($a, $b) {
            return $b['moyenneAnnuelle'] <=> $a['moyenneAnnuelle'];
        });

        $top5 = array_slice($resultats, 0, 5);

        // Ajouter le rang pour chaque élève
        foreach ($top5 as $index => &$resultat) {
            $resultat['rang'] = $index + 1;
        }

        // Récupérer les informations de l'établissement
        $etablissement = \App\Models\Etablissement::first();

        return view('notes.annuel.satisfecit', compact('classe', 'top5', 'anneeScolaireActive', 'etablissement'));
    }
}