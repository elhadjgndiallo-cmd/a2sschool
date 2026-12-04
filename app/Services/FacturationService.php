<?php

namespace App\Services;

use App\Models\AnneeScolaire;
use App\Models\Eleve;
use App\Models\Facture;
use App\Models\FactureLigne;
use App\Models\FraisScolarite;
use App\Models\Paiement;
use App\Models\TarifClasse;
use App\Models\TranchePaiement;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class FacturationService
{
    private const TYPES_MENSUELS = ['scolarite', 'cantine', 'transport'];

    /** Mois facturables de l'année scolaire : octobre → juin (9 mois). */
    private const MOIS_FACTURATION_ANNEE = [10, 11, 12, 1, 2, 3, 4, 5, 6];

    private const LABELS_TYPE = [
        'scolarite' => 'Scolarité',
        'cantine' => 'Cantine',
        'transport' => 'Transport',
        'inscription' => 'Inscription',
        'reinscription' => 'Réinscription',
        'uniforme' => 'Uniforme',
        'livres' => 'Livres',
        'autre' => 'Autres frais',
    ];

    private const TYPES_ENTREE = ['inscription', 'reinscription'];

    private const TYPES_UNITAIRES = ['uniforme', 'livres', 'autre'];

    public function __construct(
        private PaiementScolariteService $paiementScolariteService
    ) {}

    /**
     * Génère tous les frais scolaires d'un élève à partir du tarif de sa classe.
     */
    public function genererFraisInscriptionEleve(
        Eleve $eleve,
        bool $gratuitInscription = false,
        bool $gratuitReinscription = false
    ): void {
        if ($eleve->exempte_frais) {
            return;
        }

        $eleve->loadMissing(['classe', 'anneeScolaire']);

        $anneeScolaire = $eleve->anneeScolaire ?? AnneeScolaire::anneeActive();
        if (!$anneeScolaire || !$eleve->classe_id) {
            return;
        }

        $tarif = $this->getTarifClasse($eleve, $anneeScolaire);
        if (!$tarif) {
            return;
        }

        DB::transaction(function () use ($eleve, $anneeScolaire, $tarif, $gratuitInscription, $gratuitReinscription) {
            $this->creerFraisEntreeInscription($eleve, $tarif, $gratuitInscription, $gratuitReinscription);
            $this->assurerFraisMensuelsScolarite($eleve, $anneeScolaire, $tarif);
            $this->creerFraisUniquesDepuisTarif($eleve, $anneeScolaire, $tarif);
        });
    }

   public function getLignesDisponibles(Eleve $eleve, ?AnneeScolaire $anneeScolaire = null): array
{
    $anneeScolaire = $anneeScolaire ?? AnneeScolaire::anneeActive();
    if (!$anneeScolaire) {
        return [];
    }

    $eleve->loadMissing(['classe']);
    $tarif = $this->getTarifClasse($eleve, $anneeScolaire);

    if ($tarif) {
        $this->assurerFraisEleve($eleve, $anneeScolaire, $tarif);
    }

    $lignes = $this->getLignesFraisUnitaires($eleve);
    if ($tarif) {
        $lignes = $lignes->merge($this->getLignesEntreeDepuisTarif($eleve, $tarif, $lignes));
    }

    if (!$tarif) {
        return $this->trierLignesDisponibles($lignes);
    }

    $moisFacturation = $this->moisAnneeScolaireFacturation($anneeScolaire);

    $fraisList = FraisScolarite::where('eleve_id', $eleve->id)
        ->whereIn('type_frais', self::TYPES_MENSUELS)
        ->where('statut', '!=', 'annule')
        ->with(['tranchesPaiement' => fn ($q) => $q->orderBy('numero_tranche')])
        ->get();

    foreach ($fraisList as $frais) {
        $this->realignerTranchesSiNecessaire($frais, $anneeScolaire);
    }
    $fraisList->load(['tranchesPaiement' => fn ($q) => $q->orderBy('numero_tranche')]);

    foreach (self::TYPES_MENSUELS as $type) {
        $montantMensuel = $this->montantMensuelTarif($tarif, $type);
        if ($montantMensuel <= 0) {
            continue;
        }

        $frais = $fraisList->firstWhere('type_frais', $type);

        foreach ($moisFacturation as $mois) {
            $tranche = $frais?->tranchesPaiement->first(
                fn (TranchePaiement $t) => Carbon::parse($t->date_echeance)->format('Y-m') === $mois->format('Y-m')
            );

            if (!$tranche && $montantMensuel > 0) {
                if (!$frais) {
                    if ($type !== 'scolarite') {
                        continue;
                    }
                    $frais = $this->assurerFrais($eleve, $anneeScolaire, $tarif, 'scolarite');
                    $fraisList->push($frais);
                }
                $tranche = $this->creerOuRealignerTrancheMois($frais, $mois, $montantMensuel, $anneeScolaire);
                if ($tranche) {
                    $frais->loadMissing('tranchesPaiement');
                }
            }

            if ($tranche) {
                $tranche = $this->reconcilierTrancheSiSoldée($tranche);
                $montantTranche = (float) $tranche->montant_tranche;
                $reste = $this->resteEffectifTranche($tranche);

                if ($tranche->statut === 'paye' || $reste <= 0.01) {
                    continue;
                }

                $moisRef = Carbon::parse($tranche->date_echeance)->startOfMonth();
                $libelle = $this->libelleLigne($type, $moisRef);

                $lignes->push($this->formatLigne([
                    'id' => 'tranche:' . $tranche->id,
                    'source' => 'tranche',
                    'type_frais' => $type,
                    'mois' => $moisRef->format('Y-m-d'),
                    'libelle' => $libelle,
                    'libelle_mois' => self::formatLibelleMois($moisRef),
                    'montant' => $reste,
                    'montant_du_mois' => round($montantTranche, 2),
                    'partiel' => $reste + 0.00001 < $montantTranche,
                    'tranche_id' => $tranche->id,
                    'frais_id' => $frais->id,
                ]));
            }
        }
    }

    return $this->trierLignesDisponibles($lignes);
}

    public function aFraisImpayes(Eleve $eleve, ?AnneeScolaire $anneeScolaire = null): bool
    {
        if ($eleve->exempte_frais) {
            return false;
        }

        if (count($this->getLignesDisponibles($eleve, $anneeScolaire)) > 0) {
            return true;
        }

        return FraisScolarite::where('eleve_id', $eleve->id)
            ->whereIn('statut', ['en_attente', 'en_retard'])
            ->exists();
    }

    /**
     * @param  array<int, array{id: string, montant: float}>  $lignesSelection
     * @return array{sous_total: float, montant_remise: float, total: float, lignes: array<int, array<string, mixed>>}
     */
    public function calculerTotaux(array $lignesSelection, string $remiseType, float $remiseValeur): array
    {
        $lignesTriees = $this->ordonnerLignesPourPaiement($lignesSelection);
        $sousTotal = round(collect($lignesTriees)->sum('montant'), 2);
        $montantRemiseDemandee = $this->calculerMontantRemise($sousTotal, $remiseType, $remiseValeur);
        
        // CORRECTION : Permettre les remises illimitées sur le sous-total complet
        // Ne plus limiter au sousTotalRemisable pour permettre les remises > montant remisable
        $montantRemise = $montantRemiseDemandee;
        
        $total = max(0, round($sousTotal - $montantRemise, 2));
        $lignesAvecDu = $this->lignesAvecMontantDu($lignesSelection, $montantRemise);

        return [
            'sous_total' => $sousTotal,
            'montant_remise' => $montantRemise,
            'total' => $total,
            'lignes' => $lignesAvecDu,
        ];
    }

    /**
     * Chaque ligne conserve son montant brut (inscription 30 000, scolarité 120 000, etc.).
     * La remise globale ne réduit pas le montant dû affiché par ligne.
     *
     * @param  array<int, array<string, mixed>>  $lignesSelection
     * @return array<int, array<string, mixed>>
     */
    private function lignesAvecMontantDu(array $lignesSelection, float $montantRemise): array
    {
        unset($montantRemise);

        $lignesTriees = $this->ordonnerLignesPourPaiement($lignesSelection);
        $result = [];

        foreach ($lignesTriees as $ligne) {
            $brut = round((float) $ligne['montant'], 2);

            $result[] = array_merge($ligne, [
                'montant_brut' => $brut,
                'montant_du' => $brut,
                'remise_ligne' => 0,
                'montant_remise' => 0,
                'montant_net' => $brut,
            ]);
        }

        return $result;
    }

    /**
     * Montant sur lequel une remise globale peut être appliquée (hors inscription / réinscription).
     *
     * @param  array<int, array<string, mixed>>  $lignes
     */
    private function sousTotalRemisable(array $lignes): float
    {
        // Toutes les lignes participent au calcul de la remise
        return round(
            collect($lignes)->sum(fn (array $ligne) => (float) $ligne['montant']),
            2
        );
    }

    private function estLigneRemisable(array $ligne): bool
    {
        // TOUTES les lignes sont remisables maintenant
        // La remise s'applique au total global, pas ligne par ligne
        return true;
    }

    /**
     * Calcule les totaux avec un montant versé pouvant être inférieur au total dû
     * (paiement partiel ou avance sur le mois suivant).
     * IMPORTANT : Accepte les remises illimitées (même > 100% du montant)
     *
     * @param  array<int, array<string, mixed>>  $lignesSelection
     * @return array{sous_total: float, montant_remise: float, total_du: float, montant_verse: float, total: float, reste_a_payer: float, lignes: array<int, array<string, mixed>>}
     */
    public function calculerTotauxAvecVersement(
        array $lignesSelection,
        string $remiseType,
        float $remiseValeur,
        float $montantVerse
    ): array {
        $lignesTriees = $this->ordonnerLignesPourPaiement($lignesSelection);
        $totaux = $this->calculerTotaux($lignesTriees, $remiseType, $remiseValeur);
        $totalDu = round((float) $totaux['total'], 2);
        $montantRemise = round((float) $totaux['montant_remise'], 2);

        $montantVerse = round($montantVerse, 2);
        if ($montantVerse <= 0) {
            throw new \RuntimeException('Le montant versé doit être supérieur à zéro.');
        }

        // Remise >= 100 % : total net = 0, le versement est symbolique
        if ($totalDu <= 0) {
            $lignesPayees = $this->repartirCashEtRemiseSurLignes(
                $totaux['lignes'],
                $montantVerse,
                $montantRemise
            );

            return [
                'sous_total' => $totaux['sous_total'],
                'montant_remise' => $montantRemise,
                'total_du' => 0,
                'montant_verse' => $montantVerse,
                'total' => $montantVerse,
                'reste_a_payer' => 0,
                'lignes' => $lignesPayees,
            ];
        }

        if ($montantVerse > $totalDu + 1) {
            throw new \RuntimeException(
                'Le montant versé (' . number_format($montantVerse, 0, ',', ' ')
                . ' GNF) dépasse le total dû (' . number_format($totalDu, 0, ',', ' ') . ' GNF).'
            );
        }

        $resteAPayer = max(0, round($totalDu - $montantVerse, 2));
        $lignesPayees = $this->repartirCashEtRemiseSurLignes(
            $totaux['lignes'],
            $montantVerse,
            $montantRemise
        );

        return [
            'sous_total' => $totaux['sous_total'],
            'montant_remise' => $montantRemise,
            'total_du' => $totalDu,
            'montant_verse' => $montantVerse,
            'total' => $montantVerse,
            'reste_a_payer' => $resteAPayer,
            'lignes' => $lignesPayees,
        ];
    }

    /**
     * Répartit le cash puis la remise sur chaque ligne (FIFO).
     * Si cash + remise = sous-total, toutes les lignes sont soldées (aucun reste).
     *
     * @param  array<int, array<string, mixed>>  $lignes
     * @return array<int, array<string, mixed>>
     */
    private function repartirCashEtRemiseSurLignes(array $lignes, float $montantVerse, float $montantRemise): array
    {
        $cashRestant = round($montantVerse, 2);
        $remiseRestante = round($montantRemise, 2);
        $lignesPayees = [];

        foreach ($lignes as $ligne) {
            $brut = round((float) ($ligne['montant_brut'] ?? $ligne['montant'] ?? 0), 2);
            if ($brut <= 0) {
                continue;
            }

            $libelle = $this->nettoyerLibelleAffichage($ligne['libelle'] ?? '');

            if ($cashRestant <= 0.01 && $remiseRestante <= 0.01) {
                $lignesPayees[] = array_merge($ligne, [
                    'libelle' => $libelle,
                    'montant_brut' => $brut,
                    'montant_du' => $brut,
                    'montant_remise' => 0,
                    'montant_net' => 0,
                    'remise_ligne' => 0,
                    'reste' => $brut,
                    'partiel' => false,
                    'non_paye' => true,
                ]);
                continue;
            }

            $payeCash = round(min($brut, max(0, $cashRestant)), 2);
            $manque = round($brut - $payeCash, 2);
            $remiseLigne = round(min($manque, max(0, $remiseRestante)), 2);
            $couvert = round($payeCash + $remiseLigne, 2);
            $resteLigne = max(0, round($brut - $couvert, 2));

            $lignesPayees[] = array_merge($ligne, [
                'libelle' => $libelle,
                'montant_brut' => $brut,
                'montant_du' => $brut,
                'montant_remise' => $remiseLigne,
                'montant_net' => $payeCash,
                'remise_ligne' => $remiseLigne,
                'reste' => $resteLigne,
                'partiel' => $resteLigne > 0.01,
                'non_paye' => $couvert <= 0.01,
            ]);

            $cashRestant = round($cashRestant - $payeCash, 2);
            $remiseRestante = round($remiseRestante - $remiseLigne, 2);
        }

        return $lignesPayees;
    }

    /**
     * Répartit un montant versé sur les mois impayés (FIFO), avec paiement partiel possible.
     * Ex. 300 000 GNF sur des mois à 120 000 → 120 000 + 120 000 + 60 000 (partiel).
     *
     * @return array<int, array<string, mixed>>
     */
    public function repartirMontantSurMois(
        Eleve $eleve,
        string $typeFrais,
        float $montantNet,
        ?AnneeScolaire $anneeScolaire = null
    ): array {
        if ($montantNet <= 0) {
            throw new \RuntimeException('Le montant versé doit être supérieur à zéro.');
        }

        if (!in_array($typeFrais, self::TYPES_MENSUELS, true)) {
            throw new \RuntimeException('Type de frais invalide pour la répartition.');
        }

        $lignes = collect($this->getLignesDisponibles($eleve, $anneeScolaire))
            ->where('type_frais', $typeFrais)
            ->sortBy('mois')
            ->values();

        if ($lignes->isEmpty()) {
            throw new \RuntimeException('Aucun mois impayé disponible pour ce type de frais.');
        }

        $reste = round($montantNet, 2);
        $allocation = [];

        foreach ($lignes as $ligne) {
            if ($reste <= 0) {
                break;
            }

            $du = round((float) $ligne['montant'], 2);
            $verse = round(min($du, $reste), 2);

            if ($verse <= 0) {
                continue;
            }

            $partiel = $verse + 0.00001 < $du;
            $libelle = $this->nettoyerLibelleAffichage($ligne['libelle'] ?? '');

            $allocation[] = [
                'id' => $ligne['id'],
                'source' => $ligne['source'],
                'type_frais' => $ligne['type_frais'],
                'mois' => $ligne['mois'],
                'libelle' => $libelle,
                'montant' => $verse,
                'montant_du_mois' => (float) ($ligne['montant_du_mois'] ?? $du),
                'partiel' => $partiel,
                'tranche_id' => $ligne['tranche_id'],
                'frais_id' => $ligne['frais_id'],
            ];

            $reste = round($reste - $verse, 2);
        }

        if ($reste > 0.01) {
            throw new \RuntimeException(
                'Le montant versé dépasse les frais dus pour « ' . (self::LABELS_TYPE[$typeFrais] ?? $typeFrais)
                . ' ». Surplus : ' . number_format($reste, 0, ',', ' ') . ' GNF. '
                . 'Réduisez le montant ou attendez que de nouveaux mois soient ouverts.'
            );
        }

        return $allocation;
    }

    /**
     * Aperçu de la répartition pour le mode « montant versé ».
     */
    public function previewRepartitionMontant(
        Eleve $eleve,
        string $typeFrais,
        float $montantVerse,
        string $remiseType,
        float $remiseValeur
    ): array {
        $montantVerse = round($montantVerse, 2);
        $montantRemise = $this->calculerMontantRemise($montantVerse, $remiseType, $remiseValeur);
        $montantNet = max(0, round($montantVerse - $montantRemise, 2));

        $lignes = $this->repartirMontantSurMois($eleve, $typeFrais, $montantNet);

        return [
            'sous_total' => $montantVerse,
            'montant_remise' => $montantRemise,
            'total' => $montantNet,
            'lignes' => array_map(fn ($l) => [
                'libelle' => $l['libelle'],
                'montant' => $l['montant'],
                'partiel' => $l['partiel'],
            ], $lignes),
        ];
    }

    public function emettreFacture(array $data): Facture
    {
        $eleve = Eleve::with('classe')->findOrFail($data['eleve_id']);
        $anneeScolaire = AnneeScolaire::anneeActive();

        if (!$anneeScolaire) {
            throw new \RuntimeException('Aucune année scolaire active.');
        }

        if ($eleve->exempte_frais) {
            throw new \RuntimeException('Cet élève est exempté de frais de scolarité.');
        }

        if ($eleve->annee_scolaire_id !== $anneeScolaire->id) {
            throw new \RuntimeException('L\'élève n\'appartient pas à l\'année scolaire active.');
        }

        $preparation = $this->preparerDonneesEmission($data, $eleve, $anneeScolaire);

        return DB::transaction(function () use ($data, $eleve, $anneeScolaire, $preparation) {
            $facture = Facture::create([
                'eleve_id' => $eleve->id,
                'annee_scolaire_id' => $anneeScolaire->id,
                'date_facture' => $data['date_facture'],
                'date_echeance' => $data['date_echeance'] ?? null,
                'sous_total' => $preparation['totaux']['sous_total'],
                'remise_type' => $data['remise_type'],
                'remise_valeur' => $data['remise_valeur'],
                'montant_remise' => $preparation['totaux']['montant_remise'],
                'total' => $preparation['totaux']['total'],
                'mode_paiement' => $data['mode_paiement'],
                'reference_paiement' => $preparation['reference'],
                'observations' => $preparation['observations'],
                'statut' => $this->statutDepuisTotaux($preparation['totaux']),
                'genere_par' => auth()->id(),
            ]);

            $this->enregistrerLignesEtPaiementsFacture(
                $facture,
                $eleve,
                $anneeScolaire,
                $preparation['tarif'],
                $preparation['totaux'],
                $data,
                $facture->numero_facture,
                $preparation['observations']
            );

            $this->paiementScolariteService->creerEntreeComptableFacture($facture);

            return $facture->load(['lignes', 'eleve.utilisateur', 'eleve.classe', 'generePar']);
        });
    }

    public function getLignesPourEditionFacture(Facture $facture): array
    {
        $facture->loadMissing(['lignes.tranchePaiement', 'eleve', 'anneeScolaire']);
        $disponibles = collect($this->getLignesDisponibles($facture->eleve, $facture->anneeScolaire))->keyBy('id');

        foreach ($facture->lignes as $ligne) {
            $id = $this->ligneIdFromFactureLigne($ligne);
            $mois = Carbon::parse($ligne->mois);
            $libelle = $this->nettoyerLibelleAffichage($ligne->libelle) ?: $ligne->libelle;
            $montant = $this->montantLigneFacturePourEdition($ligne, $disponibles->get($id));

            if ($disponibles->has($id)) {
                $existing = $disponibles->get($id);
                $disponibles->put($id, $this->formatLigne(array_merge($existing, [
                    'libelle' => $libelle,
                    'montant' => $montant,
                    'montant_du_mois' => (float) ($existing['montant_du_mois'] ?? $montant),
                    'facture_actuelle' => true,
                ])));

                continue;
            }

            $disponibles->put($id, $this->formatLigne([
                'id' => $id,
                'source' => $ligne->tranche_paiement_id
                    ? 'tranche'
                    : ($ligne->frais_scolarite_id ? 'frais' : 'tarif'),
                'type_frais' => $ligne->type_frais,
                'mois' => $mois->format('Y-m-d'),
                'libelle' => $libelle,
                'montant' => $montant,
                'montant_du_mois' => $montant,
                'partiel' => false,
                'tranche_id' => $ligne->tranche_paiement_id,
                'frais_id' => $ligne->frais_scolarite_id,
                'facture_actuelle' => true,
            ]));
        }

        return $disponibles->values()
            ->sortBy([['mois', 'asc'], ['type_frais', 'asc']])
            ->values()
            ->all();
    }

    public function getLignesSelectionIdsFromFacture(Facture $facture): array
    {
        $facture->loadMissing('lignes');

        return $facture->lignes
            ->map(fn (FactureLigne $ligne) => $this->ligneIdFromFactureLigne($ligne))
            ->unique()
            ->values()
            ->all();
    }

    public function modifierFacture(Facture $facture, array $data): Facture
    {
        if (!$facture->estModifiable()) {
            throw new \RuntimeException('Seules les factures payées ou en cours peuvent être modifiées.');
        }

        $eleve = Eleve::with('classe')->findOrFail($facture->eleve_id);
        $anneeScolaire = $facture->anneeScolaire ?? AnneeScolaire::find($facture->annee_scolaire_id);

        if (!$anneeScolaire) {
            throw new \RuntimeException('Année scolaire introuvable pour cette facture.');
        }

        if ((int) ($data['eleve_id'] ?? $eleve->id) !== (int) $facture->eleve_id) {
            throw new \RuntimeException('Impossible de changer l\'élève d\'une facture existante.');
        }

        return DB::transaction(function () use ($facture, $eleve, $anneeScolaire, $data) {
            // Annuler d'abord les paiements pour recalculer sur les vrais restes dus
            $this->annulerEffetsFacture($facture);

            $preparation = $this->preparerDonneesEmission($data, $eleve, $anneeScolaire);

            $facture->update([
                'date_facture' => $preparation['data']['date_facture'],
                'date_echeance' => $preparation['data']['date_echeance'] ?? null,
                'sous_total' => $preparation['totaux']['sous_total'],
                'remise_type' => $preparation['data']['remise_type'],
                'remise_valeur' => $preparation['data']['remise_valeur'],
                'montant_remise' => $preparation['totaux']['montant_remise'],
                'total' => $preparation['totaux']['total'],
                'mode_paiement' => $preparation['data']['mode_paiement'],
                'reference_paiement' => $preparation['reference'],
                'observations' => $preparation['observations'],
                'statut' => $this->statutDepuisTotaux($preparation['totaux']),
            ]);

            $this->enregistrerLignesEtPaiementsFacture(
                $facture,
                $eleve,
                $anneeScolaire,
                $preparation['tarif'],
                $preparation['totaux'],
                $preparation['data'],
                $facture->numero_facture,
                $preparation['observations']
            );

            $this->paiementScolariteService->mettreAJourEntreeComptableFacture($facture->fresh(['lignes']));

            return $facture->fresh(['lignes', 'eleve.utilisateur', 'eleve.classe', 'generePar']);
        });
    }

    /**
     * Encaisse le solde restant d'une facture en cours sans repasser par l'écran de modification.
     */
    public function payerResteFacture(Facture $facture, array $data): Facture
    {
        if ($facture->statut !== 'en_cours') {
            throw new \RuntimeException('Seules les factures en cours peuvent recevoir un paiement du solde.');
        }

        if ($facture->estFactureComplement()) {
            throw new \RuntimeException('Impossible de payer un solde sur une facture complémentaire.');
        }

        $reste = $facture->resteAPayer();
        if ($reste <= 0.01) {
            throw new \RuntimeException('Cette facture est déjà entièrement payée.');
        }

        $eleve = Eleve::with('classe')->findOrFail($facture->eleve_id);
        $anneeScolaire = $facture->anneeScolaire ?? AnneeScolaire::find($facture->annee_scolaire_id);

        if (!$anneeScolaire) {
            throw new \RuntimeException('Année scolaire introuvable pour cette facture.');
        }

        if ($eleve->exempte_frais) {
            throw new \RuntimeException('Cet élève est exempté de frais de scolarité.');
        }

        $tarif = $this->getTarifClasse($eleve, $anneeScolaire);
        if ($tarif) {
            $this->assurerFraisEleve($eleve, $anneeScolaire, $tarif);
        }

        $datePaiement = $data['date_paiement'] ?? now()->toDateString();

        $observationsComplement = 'Solde de la facture ' . $facture->numero_facture;
        if (!empty($data['observations'])) {
            $observationsComplement .= ' | ' . trim($data['observations']);
        }

        return DB::transaction(function () use (
            $facture,
            $data,
            $eleve,
            $anneeScolaire,
            $tarif,
            $datePaiement,
            $observationsComplement
        ) {
            $facture->loadMissing('lignes');
            $snapshotHorsFacture = $this->snapshotTranchesHorsFacture($eleve, $facture);
            $lignesCalculees = $this->lignesResteDepuisFacture($facture);

            if ($lignesCalculees === []) {
                throw new \RuntimeException(
                    'Aucun reste dû n\'a été trouvé sur les mois de cette facture. '
                    . 'Les autres mois non cochés ne sont pas débités.'
                );
            }

            $montantReste = round(
                collect($lignesCalculees)->sum(fn (array $ligne) => (float) $ligne['montant_net']),
                2
            );

            if ($montantReste <= 0.01) {
                throw new \RuntimeException('Cette facture est déjà entièrement payée.');
            }

            $factureComplement = Facture::create([
                'eleve_id' => $facture->eleve_id,
                'annee_scolaire_id' => $facture->annee_scolaire_id,
                'facture_origine_id' => $facture->id,
                'date_facture' => $datePaiement,
                'date_echeance' => null,
                'sous_total' => $montantReste,
                'remise_type' => 'montant',
                'remise_valeur' => 0,
                'montant_remise' => 0,
                'total' => $montantReste,
                'mode_paiement' => $data['mode_paiement'],
                'reference_paiement' => $data['reference_paiement'] ?? null,
                'observations' => $observationsComplement,
                'statut' => 'payee',
                'genere_par' => auth()->id(),
            ]);

            $dataEmission = [
                'date_facture' => $datePaiement,
                'mode_paiement' => $data['mode_paiement'],
            ];

            $this->enregistrerLignesEtPaiementsFacture(
                $factureComplement,
                $eleve,
                $anneeScolaire,
                $tarif,
                [
                    'sous_total' => $montantReste,
                    'montant_remise' => 0,
                    'total' => $montantReste,
                    'lignes' => $lignesCalculees,
                ],
                $dataEmission,
                $factureComplement->numero_facture,
                $observationsComplement
            );

            $this->restaurerTranchesHorsFacture($snapshotHorsFacture, $factureComplement);

            $this->paiementScolariteService->creerEntreeComptableFacture($factureComplement->fresh(['lignes']));

            // Facture initiale : seul le statut passe à payée (montant et entrée comptable inchangés)
            $facture->update(['statut' => 'payee']);

            return $factureComplement->fresh(['lignes', 'eleve.utilisateur', 'eleve.classe', 'generePar', 'factureOrigine']);
        });
    }

    /**
     * Solde uniquement les mois / frais déjà présents sur la facture d'origine.
     *
     * @return array<int, array<string, mixed>>
     */
    private function lignesResteDepuisFacture(Facture $facture): array
    {
        $facture->loadMissing('lignes');

        $resteFacture = max(0, round(
            (float) $facture->sous_total - (float) $facture->montant_remise - (float) $facture->total,
            2
        ));
        if ($resteFacture <= 0.01) {
            return [];
        }

        $lignes = [];
        $alloue = 0.0;

        foreach ($facture->lignes as $ligne) {
            if ($alloue + 0.01 >= $resteFacture) {
                break;
            }

            $resteLigne = round(
                (float) $ligne->montant_brut - (float) $ligne->montant_net - (float) $ligne->montant_remise,
                2
            );
            if ($resteLigne <= 0.01) {
                continue;
            }

            $montantDuMois = $resteLigne;
            $place = $resteLigne;

            if ($ligne->tranche_paiement_id) {
                $tranche = TranchePaiement::find($ligne->tranche_paiement_id);
                if (!$tranche) {
                    continue;
                }

                $place = max(0, round((float) $tranche->montant_tranche - (float) $tranche->montant_paye, 2));
                if ($place <= 0.01) {
                    continue;
                }

                $montantDuMois = round((float) $tranche->montant_tranche, 2);
                $place = min($resteLigne, $place);
            } elseif ($ligne->frais_scolarite_id) {
                $frais = FraisScolarite::find($ligne->frais_scolarite_id);
                if (!$frais) {
                    continue;
                }

                $place = min($resteLigne, max(0, round((float) $frais->montant_restant, 2)));
                $montantDuMois = round((float) $frais->montant, 2);
            }

            $verse = min($place, round($resteFacture - $alloue, 2));
            if ($verse <= 0.01) {
                continue;
            }

            $lignes[] = $this->formatLigneReste($ligne, $verse, $montantDuMois);
            $alloue = round($alloue + $verse, 2);
        }

        return $lignes;
    }

    /**
     * @return array<string, mixed>
     */
    private function formatLigneReste(FactureLigne $ligne, float $verse, float $montantDuMois): array
    {
        return [
            'id' => $this->ligneIdFromFactureLigne($ligne),
            'source' => $ligne->tranche_paiement_id
                ? 'tranche'
                : ($ligne->frais_scolarite_id ? 'frais' : 'tarif'),
            'type_frais' => $ligne->type_frais,
            'mois' => Carbon::parse($ligne->mois)->format('Y-m-d'),
            'libelle' => 'Reste à payer',
            'montant' => $verse,
            'montant_brut' => $verse,
            'montant_du_mois' => $montantDuMois,
            'montant_remise' => 0,
            'montant_net' => $verse,
            'remise_ligne' => 0,
            'tranche_id' => $ligne->tranche_paiement_id,
            'frais_id' => $ligne->frais_scolarite_id,
            'partiel' => false,
        ];
    }

    /**
     * @return array<int, array{montant_paye: float, montant_tranche: float, statut: string}>
     */
    private function snapshotTranchesHorsFacture(Eleve $eleve, Facture $facture): array
    {
        $idsFacture = $facture->lignes
            ->pluck('tranche_paiement_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($idsFacture === []) {
            return [];
        }

        $tranches = TranchePaiement::query()
            ->whereHas('fraisScolarite', fn ($q) => $q->where('eleve_id', $eleve->id)->where('statut', '!=', 'annule'))
            ->whereNotIn('id', $idsFacture)
            ->get();

        $snapshot = [];
        foreach ($tranches as $tranche) {
            $snapshot[(int) $tranche->id] = [
                'montant_paye' => round((float) $tranche->montant_paye, 2),
                'montant_tranche' => round((float) $tranche->montant_tranche, 2),
                'statut' => (string) $tranche->statut,
            ];
        }

        return $snapshot;
    }

    /**
     * Remet à l'état initial tout mois non coché sur la facture d'origine
     * s'il a été touché par l'encaissement du solde.
     *
     * @param  array<int, array{montant_paye: float, montant_tranche: float, statut: string}>  $snapshot
     */
    private function restaurerTranchesHorsFacture(array $snapshot, Facture $factureComplement): void
    {
        if ($snapshot === []) {
            return;
        }

        foreach ($snapshot as $trancheId => $etat) {
            $tranche = TranchePaiement::find($trancheId);
            if (!$tranche) {
                continue;
            }

            $payeActuel = round((float) $tranche->montant_paye, 2);
            $montantActuel = round((float) $tranche->montant_tranche, 2);
            $inchange = abs($payeActuel - $etat['montant_paye']) <= 0.01
                && abs($montantActuel - $etat['montant_tranche']) <= 0.01
                && $tranche->statut === $etat['statut'];

            if ($inchange) {
                continue;
            }

            Paiement::query()
                ->where('tranche_paiement_id', $trancheId)
                ->where('reference_paiement', $factureComplement->numero_facture)
                ->delete();

            $factureComplement->lignes()
                ->where('tranche_paiement_id', $trancheId)
                ->delete();

            $tranche->update([
                'montant_paye' => $etat['montant_paye'],
                'montant_tranche' => $etat['montant_tranche'],
                'statut' => $etat['statut'],
            ]);
        }
    }

    /**
     * Recolle un encaissement de solde posé sur un mois non coché
     * vers les mois de la facture d'origine, et remet l'autre mois à zéro.
     */
    public function reparerSoldesResteHorsFacture(Eleve $eleve): void
    {
        $appliquer = function () use ($eleve): void {
            $complements = Facture::query()
                ->with(['lignes.paiement', 'lignes.tranchePaiement', 'factureOrigine.lignes'])
                ->where('eleve_id', $eleve->id)
                ->whereNotNull('facture_origine_id')
                ->where('statut', '!=', 'annulee')
                ->get();

            foreach ($complements as $complement) {
                $this->reparerUnComplementHorsFacture($complement);
            }
        };

        if (DB::transactionLevel() > 0) {
            $appliquer();

            return;
        }

        DB::transaction($appliquer);
    }

    private function reparerUnComplementHorsFacture(Facture $complement): void
    {
        $origine = $complement->factureOrigine;
        if (!$origine) {
            return;
        }

        $origine->loadMissing('lignes');
        $idsOrigine = $origine->lignes
            ->pluck('tranche_paiement_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($idsOrigine === []) {
            return;
        }

        foreach ($idsOrigine as $trancheOrigineId) {
            $trancheOrigine = TranchePaiement::find($trancheOrigineId);
            if ($trancheOrigine) {
                $this->normaliserMontantPayeTranche($trancheOrigine);
            }
        }

        foreach ($complement->lignes as $ligne) {
            $trancheId = (int) $ligne->tranche_paiement_id;
            if ($trancheId <= 0 || in_array($trancheId, $idsOrigine, true)) {
                continue;
            }

            $montant = round((float) $ligne->montant_net, 2);
            if ($montant <= 0.01) {
                continue;
            }

            $cible = $this->trancheOriginePourReste($origine, $montant);
            if (!$cible) {
                $this->remettreTrancheSansCePaiement($ligne);
                continue;
            }

            $this->deplacerPaiementComplementVersTranche($ligne, $cible, $complement);
        }
    }

    private function trancheOriginePourReste(Facture $origine, float $montant): ?TranchePaiement
    {
        $avecResteLigne = null;
        $avecPlace = null;

        foreach ($origine->lignes as $ligne) {
            if (!$ligne->tranche_paiement_id) {
                continue;
            }

            $resteLigne = round(
                (float) $ligne->montant_brut - (float) $ligne->montant_net - (float) $ligne->montant_remise,
                2
            );

            $tranche = TranchePaiement::find($ligne->tranche_paiement_id);
            if (!$tranche) {
                continue;
            }

            $this->normaliserMontantPayeTranche($tranche);
            $tranche->refresh();

            $place = max(0, round((float) $tranche->montant_tranche - (float) $tranche->montant_paye, 2));
            if ($place <= 0.01) {
                continue;
            }

            if ($resteLigne > 0.01 && !$avecResteLigne) {
                $avecResteLigne = $tranche;
            }
            if (!$avecPlace) {
                $avecPlace = $tranche;
            }
        }

        return $avecResteLigne ?? $avecPlace;
    }

    private function deplacerPaiementComplementVersTranche(
        FactureLigne $ligne,
        TranchePaiement $cible,
        Facture $complement
    ): void {
        $source = $ligne->tranchePaiement ?: TranchePaiement::find($ligne->tranche_paiement_id);
        $montant = round((float) $ligne->montant_net, 2);
        if (!$source || $montant <= 0.01 || (int) $source->id === (int) $cible->id) {
            return;
        }

        $paiement = $ligne->paiement
            ?? Paiement::query()
                ->where('tranche_paiement_id', $source->id)
                ->where('reference_paiement', $complement->numero_facture)
                ->first();

        if ($paiement) {
            $paiement->update(['tranche_paiement_id' => $cible->id]);
        }

        $ligne->update([
            'tranche_paiement_id' => $cible->id,
            'frais_scolarite_id' => $cible->frais_scolarite_id,
            'mois' => Carbon::parse($cible->date_echeance)->startOfMonth()->format('Y-m-d'),
        ]);

        $this->recalculerMontantPayeDepuisPaiements($source);
        $this->recalculerMontantPayeDepuisPaiements($cible);
    }

    private function remettreTrancheSansCePaiement(FactureLigne $ligne): void
    {
        $source = $ligne->tranchePaiement ?: TranchePaiement::find($ligne->tranche_paiement_id);
        if (!$source) {
            return;
        }

        $montant = round((float) $ligne->montant_net, 2);
        $nouveau = max(0, round((float) $source->montant_paye - $montant, 2));
        $source->update([
            'montant_paye' => $nouveau,
            'statut' => $nouveau + 0.01 >= (float) $source->montant_tranche ? 'paye' : 'en_attente',
            'date_paiement' => $nouveau > 0.01 ? $source->date_paiement : null,
        ]);
    }

    /**
     * Annule un "soldé" artificiel (reste d'une facture compté comme remise)
     * pour ne garder que le cash réellement encaissé + les vraies remises.
     */
    private function normaliserMontantPayeTranche(TranchePaiement $tranche): void
    {
        $cash = round((float) Paiement::query()
            ->where('tranche_paiement_id', $tranche->id)
            ->sum('montant_paye'), 2);
        $remise = round((float) FactureLigne::query()
            ->where('tranche_paiement_id', $tranche->id)
            ->whereHas('facture', fn ($q) => $q->where('statut', 'payee'))
            ->sum('montant_remise'), 2);

        $attendu = min(
            round((float) $tranche->montant_tranche, 2),
            round($cash + $remise, 2)
        );
        $actuel = round((float) $tranche->montant_paye, 2);

        if (abs($actuel - $attendu) <= 0.01) {
            return;
        }

        $tranche->update([
            'montant_paye' => $attendu,
            'statut' => $attendu + 0.01 >= (float) $tranche->montant_tranche ? 'paye' : 'en_attente',
            'date_paiement' => $attendu > 0.01 ? $tranche->date_paiement : null,
        ]);
    }

    private function recalculerMontantPayeDepuisPaiements(TranchePaiement $tranche): void
    {
        $tranche->refresh();
        $this->normaliserMontantPayeTranche($tranche);
    }

    public function supprimerFacture(Facture $facture): void
    {
        // Permettre la suppression des factures annulées pour nettoyage
        // if ($facture->statut === 'annulee') {
        //     throw new \RuntimeException('Cette facture est déjà annulée.');
        // }

        DB::transaction(function () use ($facture) {
            $facture->load(['lignes.paiement', 'lignes.tranchePaiement', 'factureOrigine.lignes']);
            $contexteComplement = $this->contexteAnnulationComplement($facture);

            if ($facture->statut !== 'annulee') {
                $this->annulerEffetsFacture($facture);
            }
            $facture->delete();

            if ($contexteComplement) {
                $this->restaurerOrigineApresComplement($contexteComplement);
            }
        });
    }

    /**
     * Annule une facture : retire paiements, tranches et entrée comptable, conserve la facture en historique.
     */
    public function annulerFacture(Facture $facture): void
    {
        if ($facture->statut === 'annulee') {
            throw new \RuntimeException('Cette facture est déjà annulée.');
        }

        DB::transaction(function () use ($facture) {
            $facture->load(['lignes.paiement', 'lignes.tranchePaiement', 'factureOrigine.lignes']);
            $contexteComplement = $this->contexteAnnulationComplement($facture);

            $this->annulerEffetsFacture($facture);
            $facture->update(['statut' => 'annulee']);

            if ($contexteComplement) {
                $this->restaurerOrigineApresComplement($contexteComplement);
            }
        });
    }

    /**
     * @return array{origine: Facture, tranche_ids: array<int, int>}|null
     */
    private function contexteAnnulationComplement(Facture $facture): ?array
    {
        if (!$facture->estFactureComplement()) {
            return null;
        }

        $origine = $facture->factureOrigine ?: Facture::find($facture->facture_origine_id);
        if (!$origine) {
            return null;
        }

        $origine->loadMissing('lignes');
        $facture->loadMissing('lignes');

        $trancheIds = $origine->lignes
            ->pluck('tranche_paiement_id')
            ->merge($facture->lignes->pluck('tranche_paiement_id'))
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        return [
            'origine' => $origine,
            'tranche_ids' => $trancheIds,
        ];
    }

    /**
     * Après annulation d'un reste : le mois redevient payable et le bouton Reste
     * réapparaît sur la facture d'origine.
     *
     * @param  array{origine: Facture, tranche_ids: array<int, int>}  $contexte
     */
    private function restaurerOrigineApresComplement(array $contexte): void
    {
        $origine = $contexte['origine'];

        foreach ($contexte['tranche_ids'] as $trancheId) {
            $tranche = TranchePaiement::find($trancheId);
            if ($tranche) {
                $this->normaliserMontantPayeTranche($tranche);
            }
        }

        $autreComplementActif = Facture::query()
            ->where('facture_origine_id', $origine->id)
            ->where('statut', '!=', 'annulee')
            ->exists();

        if ($autreComplementActif) {
            return;
        }

        $totalDu = round((float) $origine->sous_total - (float) $origine->montant_remise, 2);
        $reste = max(0, round($totalDu - (float) $origine->total, 2));

        $origine->update([
            'statut' => $reste > 0.01 ? 'en_cours' : 'payee',
        ]);
    }

    private function annulerEffetsFacture(Facture $facture): void
    {
        $facture->load(['lignes.paiement', 'lignes.tranchePaiement', 'lignes.fraisScolarite']);

        foreach ($facture->lignes as $ligne) {
            $this->paiementScolariteService->annulerPaiementFactureLigne($ligne);
        }

        $facture->lignes()->delete();
        $this->paiementScolariteService->supprimerEntreeComptableFacture($facture);
    }

    private function preparerDonneesEmission(
        array $data,
        Eleve $eleve,
        AnneeScolaire $anneeScolaire,
        ?Facture $factureEdition = null
    ): array {
        if ($eleve->exempte_frais) {
            throw new \RuntimeException('Cet élève est exempté de frais de scolarité.');
        }

        $mode = $data['mode'] ?? 'mois';
        $tarif = $this->getTarifClasse($eleve, $anneeScolaire);
        if ($tarif) {
            $this->assurerFraisEleve($eleve, $anneeScolaire, $tarif);
        }
        $reference = $data['reference_paiement'] ?? null;
        $observations = trim((string) ($data['observations'] ?? ''));
        $observations = $observations !== '' ? $observations : null;

        if ($mode === 'montant') {
            $montantVerse = round((float) ($data['montant_verse'] ?? 0), 2);
            $typeFrais = $data['type_frais_cible'] ?? 'scolarite';
            $montantRemise = $this->calculerMontantRemise($montantVerse, $data['remise_type'], (float) ($data['remise_valeur'] ?? 0));
            $montantNet = max(0, round($montantVerse - $montantRemise, 2));

            if ($montantNet <= 0) {
                throw new \RuntimeException('Le montant versé après remise doit être supérieur à zéro.');
            }

            $lignesSelection = $this->repartirMontantSurMois($eleve, $typeFrais, $montantNet, $anneeScolaire);

            $totaux = [
                'sous_total' => $montantVerse,
                'montant_remise' => $montantRemise,
                'total' => $montantNet,
                'lignes' => array_map(fn ($l) => array_merge($l, [
                    'montant_brut' => $l['montant'],
                    'montant_remise' => 0,
                    'montant_net' => $l['montant'],
                ]), $lignesSelection),
            ];

        } else {
            $lignesDisponibles = collect(
                $factureEdition
                    ? $this->getLignesPourEditionFacture($factureEdition)
                    : $this->getLignesDisponibles($eleve, $anneeScolaire)
            )->keyBy('id');

            $lignesSelection = [];

            foreach ($data['lignes'] ?? [] as $ligneId) {
                $ligne = $lignesDisponibles->get($ligneId);
                if (!$ligne) {
                    throw new \RuntimeException('Une ligne sélectionnée n\'est plus disponible.');
                }

                $lignesSelection[] = [
                    'id' => $ligne['id'],
                    'source' => $ligne['source'],
                    'type_frais' => $ligne['type_frais'],
                    'mois' => $ligne['mois'],
                    'libelle' => $ligne['libelle'],
                    'montant' => (float) $ligne['montant'],
                    'montant_du_mois' => (float) ($ligne['montant_du_mois'] ?? $ligne['montant']),
                    'tranche_id' => $ligne['tranche_id'],
                    'frais_id' => $ligne['frais_id'],
                ];
            }

            if (empty($lignesSelection)) {
                throw new \RuntimeException('Sélectionnez au moins une ligne à facturer.');
            }

            $lignesSelection = $this->ordonnerLignesPourPaiement($lignesSelection);

            $montantVerse = round((float) ($data['montant_verse'] ?? 0), 2);
            if ($montantVerse <= 0) {
                throw new \RuntimeException('Le montant versé doit être supérieur à zéro.');
            }

            $totaux = $this->calculerTotauxAvecVersement(
                $lignesSelection,
                $data['remise_type'],
                (float) ($data['remise_valeur'] ?? 0),
                $montantVerse
            );
        }

        return [
            'data' => $data,
            'totaux' => $totaux,
            'tarif' => $tarif,
            'reference' => $reference,
            'observations' => $observations,
        ];
    }

    private function enregistrerLignesEtPaiementsFacture(
        Facture $facture,
        Eleve $eleve,
        AnneeScolaire $anneeScolaire,
        ?TarifClasse $tarif,
        array $totaux,
        array $data,
        string $numeroFacture,
        ?string $observations
    ): void {
        $lignesTriees = $this->ordonnerLignesPourPaiement($totaux['lignes']);

        foreach ($lignesTriees as $ligneCalculee) {
            $montantAPayerLigne = round((float) ($ligneCalculee['montant_net'] ?? 0), 2);
            $remiseLigne = round((float) ($ligneCalculee['remise_ligne'] ?? $ligneCalculee['montant_remise'] ?? 0), 2);

            if (!empty($ligneCalculee['non_paye']) || ($montantAPayerLigne <= 0 && $remiseLigne <= 0)) {
                $this->persisterLigneFactureSansPaiement(
                    $facture,
                    $eleve,
                    $anneeScolaire,
                    $tarif,
                    $ligneCalculee
                );
                continue;
            }

            if ($this->estLigneFraisUnitaire($ligneCalculee)) {
                $frais = $this->resoudreFraisUnitaire($eleve, $tarif, $ligneCalculee);
                $montantBrut = round((float) ($ligneCalculee['montant_brut'] ?? $montantAPayerLigne + $remiseLigne), 2);
                $creditFrais = round($montantAPayerLigne + $remiseLigne, 2);
                $resteFrais = round((float) $frais->montant_restant, 2);

                if ($creditFrais - $resteFrais > 0.01) {
                    throw new \RuntimeException(
                        'Le montant pour « ' . ($ligneCalculee['libelle'] ?? '') . ' » dépasse le reste dû.'
                    );
                }

                if ($remiseLigne > 0) {
                    $frais->update([
                        'montant' => max(0, round((float) $frais->montant - $remiseLigne, 2)),
                    ]);
                    $frais->refresh();
                    $resteFrais = round((float) $frais->montant_restant, 2);
                }

                if ($montantAPayerLigne > 0.01 && $montantAPayerLigne - $resteFrais > 0.01) {
                    throw new \RuntimeException(
                        'Le montant pour « ' . ($ligneCalculee['libelle'] ?? '') . ' » dépasse le reste dû.'
                    );
                }

                $paiement = null;
                if ($montantAPayerLigne > 0.01) {
                    $paiement = Paiement::create([
                        'frais_scolarite_id' => $frais->id,
                        'montant_paye' => $montantAPayerLigne,
                        'date_paiement' => $data['date_facture'],
                        'mode_paiement' => $data['mode_paiement'],
                        'reference_paiement' => $numeroFacture,
                        'observations' => $observations,
                        'encaisse_par' => (int) auth()->id(),
                    ]);
                }

                $frais->refresh();
                if ((float) $frais->montant_restant <= 0.01) {
                    $frais->update(['statut' => 'paye']);
                }

                FactureLigne::create([
                    'facture_id' => $facture->id,
                    'type_frais' => $ligneCalculee['type_frais'],
                    'mois' => $ligneCalculee['mois'],
                    'libelle' => $ligneCalculee['libelle'],
                    'montant_brut' => $montantBrut,
                    'montant_remise' => $remiseLigne,
                    'montant_net' => $montantAPayerLigne,
                    'tranche_paiement_id' => null,
                    'frais_scolarite_id' => $frais->id,
                    'paiement_id' => $paiement?->id,
                ]);

                continue;
            }

            $tranche = $this->resoudreTranche($eleve, $anneeScolaire, $tarif, $ligneCalculee);
            $tranche->refresh();

            $resteTranche = $this->resteEffectifTranche($tranche);
            $montantAPayer = $montantAPayerLigne;
            $creditTranche = round($montantAPayer + $remiseLigne, 2);
            $brutMois = round((float) (
                $ligneCalculee['montant_brut']
                ?? $ligneCalculee['montant_du_mois']
                ?? $tranche->montant_tranche
            ), 2);

            if ($creditTranche > $resteTranche + 1) {
                throw new \RuntimeException(
                    'Le montant pour « ' . ($ligneCalculee['libelle'] ?? '') . ' » dépasse le reste dû sur la tranche.'
                );
            }

            if ($creditTranche <= 0) {
                throw new \RuntimeException(
                    'Le mois « ' . ($ligneCalculee['libelle'] ?? '') . ' » est déjà soldé. Rechargez la page et réessayez.'
                );
            }

            $paiement = $this->paiementScolariteService->enregistrerPaiementTranche(
                $tranche,
                $montantAPayer,
                $data['date_facture'],
                $data['mode_paiement'],
                $numeroFacture,
                $observations,
                (int) auth()->id(),
                false,
                $remiseLigne
            );

            FactureLigne::create([
                'facture_id' => $facture->id,
                'type_frais' => $ligneCalculee['type_frais'],
                'mois' => $ligneCalculee['mois'],
                'libelle' => $ligneCalculee['libelle'],
                'montant_brut' => $brutMois,
                'montant_remise' => $remiseLigne,
                'montant_net' => $montantAPayer,
                'tranche_paiement_id' => $tranche->id,
                'frais_scolarite_id' => $tranche->frais_scolarite_id,
                'paiement_id' => $paiement?->id,
            ]);

            $this->reconcilierTrancheSiSoldée($tranche->fresh());
        }
    }

    /**
     * Conserve sur la facture un mois (ou frais) coché mais non encore encaissé,
     * pour que le paiement du reste ne soit pas reporté sur un autre mois.
     */
    private function persisterLigneFactureSansPaiement(
        Facture $facture,
        Eleve $eleve,
        AnneeScolaire $anneeScolaire,
        ?TarifClasse $tarif,
        array $ligneCalculee
    ): void {
        $montantBrut = round((float) (
            $ligneCalculee['montant_brut']
            ?? $ligneCalculee['montant_du_mois']
            ?? $ligneCalculee['montant']
            ?? 0
        ), 2);

        if ($montantBrut <= 0.01) {
            return;
        }

        $libelle = $this->nettoyerLibelleAffichage($ligneCalculee['libelle'] ?? '') ?: ($ligneCalculee['libelle'] ?? '');
        $mois = $ligneCalculee['mois'] ?? now()->format('Y-m-d');

        if ($this->estLigneFraisUnitaire($ligneCalculee)) {
            try {
                $frais = $this->resoudreFraisUnitaire($eleve, $tarif, $ligneCalculee);
            } catch (\Throwable $e) {
                return;
            }

            FactureLigne::create([
                'facture_id' => $facture->id,
                'type_frais' => $ligneCalculee['type_frais'],
                'mois' => $mois,
                'libelle' => $libelle,
                'montant_brut' => $montantBrut,
                'montant_remise' => 0,
                'montant_net' => 0,
                'tranche_paiement_id' => null,
                'frais_scolarite_id' => $frais->id,
                'paiement_id' => null,
            ]);

            return;
        }

        try {
            $tranche = $this->resoudreTranche($eleve, $anneeScolaire, $tarif, $ligneCalculee);
        } catch (\Throwable $e) {
            return;
        }

        FactureLigne::create([
            'facture_id' => $facture->id,
            'type_frais' => $ligneCalculee['type_frais'],
            'mois' => $mois,
            'libelle' => $libelle,
            'montant_brut' => $montantBrut,
            'montant_remise' => 0,
            'montant_net' => 0,
            'tranche_paiement_id' => $tranche->id,
            'frais_scolarite_id' => $tranche->frais_scolarite_id,
            'paiement_id' => null,
        ]);
    }

    private function ligneIdFromFactureLigne(FactureLigne $ligne): string
    {
        if (!$ligne->tranche_paiement_id && $ligne->frais_scolarite_id) {
            return 'frais:' . $ligne->frais_scolarite_id;
        }

        $mois = Carbon::parse($ligne->mois);

        if ($ligne->tranche_paiement_id) {
            return 'tranche:' . $ligne->tranche_paiement_id;
        }

        if (in_array($ligne->type_frais, self::TYPES_ENTREE, true)) {
            return 'tarif:' . $ligne->type_frais;
        }

        return 'tarif:' . $ligne->type_frais . ':' . $mois->format('Y-m');
    }

    /**
     * Montant dû sur un mois déjà présent sur la facture.
     * On additionne le reste encore dû et le crédit (cash + remise) de CETTE facture,
     * sans reprendre le montant brut du mois (sinon le reste est compté deux fois).
     */
    private function montantLigneFacturePourEdition(FactureLigne $ligne, ?array $ligneDisponible = null): float
    {
        $creditFacture = round((float) $ligne->montant_net + (float) $ligne->montant_remise, 2);

        if ($ligneDisponible !== null) {
            $montant = round((float) $ligneDisponible['montant'] + $creditFacture, 2);
            $plafond = round((float) ($ligneDisponible['montant_du_mois'] ?? 0), 2);

            return $plafond > 0 ? min($montant, $plafond) : $montant;
        }

        $ligne->loadMissing('tranchePaiement');
        $tranche = $ligne->tranchePaiement;

        if ($tranche) {
            $reste = $this->resteEffectifTranche($tranche);
            $montant = round($reste + $creditFacture, 2);
            $plafond = round((float) $tranche->montant_tranche, 2);

            return $plafond > 0 ? min($montant, $plafond) : $montant;
        }

        $ligne->loadMissing('fraisScolarite');
        $frais = $ligne->fraisScolarite;
        if ($frais) {
            $reste = max(0, round((float) $frais->montant_restant, 2));
            $montant = round($reste + $creditFacture, 2);
            $plafond = round((float) $frais->montant, 2);

            return $plafond > 0 ? min($montant, $plafond) : $montant;
        }

        return $creditFacture > 0 ? $creditFacture : round((float) $ligne->montant_brut, 2);
    }

    private function resoudreTranche(
        Eleve $eleve,
        AnneeScolaire $anneeScolaire,
        ?TarifClasse $tarif,
        array $ligne
    ): TranchePaiement {
        if (($ligne['source'] ?? '') === 'frais') {
            throw new \RuntimeException('Les frais unitaires ne passent pas par une tranche mensuelle.');
        }

        if (!empty($ligne['tranche_id'])) {
            $tranche = TranchePaiement::with('fraisScolarite')->findOrFail($ligne['tranche_id']);
            if ($tranche->statut === 'paye') {
                throw new \RuntimeException("La tranche « {$ligne['libelle']} » est déjà payée.");
            }

            return $tranche;
        }

        if (!$tarif) {
            throw new \RuntimeException('Aucun tarif de classe configuré pour créer les frais manquants.');
        }

        $mois = Carbon::parse($ligne['mois'])->startOfMonth();
        $frais = $this->assurerFrais($eleve, $anneeScolaire, $tarif, $ligne['type_frais']);
        $montantMensuel = (float) ($ligne['montant_du_mois'] ?? $ligne['montant_brut'] ?? $ligne['montant'] ?? 0);

        return $this->assurerTrancheMois($frais, $mois, $montantMensuel, $anneeScolaire);
    }

    private function assurerFraisEleve(Eleve $eleve, AnneeScolaire $anneeScolaire, TarifClasse $tarif): void
    {
        $this->creerFraisEntreeInscription($eleve, $tarif, false, false);
        $this->assurerFraisMensuelsScolarite($eleve, $anneeScolaire, $tarif);
        $this->creerFraisUniquesDepuisTarif($eleve, $anneeScolaire, $tarif);
    }

    /**
     * À l'inscription / réinscription, seuls les mois de scolarité sont créés automatiquement.
     * Cantine et transport restent optionnels (tarif > 0) et ne sont pas générés ici.
     */
    private function assurerFraisMensuelsScolarite(
        Eleve $eleve,
        AnneeScolaire $anneeScolaire,
        TarifClasse $tarif
    ): void {
        $montantMensuel = $this->montantMensuelTarif($tarif, 'scolarite');
        if ($montantMensuel <= 0.01) {
            return;
        }

        $frais = $this->assurerFrais($eleve, $anneeScolaire, $tarif, 'scolarite');
        $this->creerToutesTranchesMensuellesManquantes(
            $frais,
            $this->moisAnneeScolaireFacturation($anneeScolaire),
            $montantMensuel,
            $anneeScolaire
        );
    }

    /**
     * Crée toutes les tranches mensuelles manquantes pour un frais
     * (évite les doublons et les erreurs de contrainte unique)
     */
    private function creerToutesTranchesMensuellesManquantes(
        FraisScolarite $frais,
        Collection $moisFacturation,
        float $montantMensuel,
        AnneeScolaire $anneeScolaire
    ): void {
        foreach ($moisFacturation as $mois) {
            $this->creerOuRealignerTrancheMois($frais, $mois, $montantMensuel, $anneeScolaire);
        }

        $frais->unsetRelation('tranchesPaiement');
    }

    /**
     * Garantit une tranche pour un mois de facturation (source « tranche » à l'affichage).
     * Réaligne une tranche impayée mal datée, ou crée une nouvelle tranche si le numéro est occupé par une tranche payée.
     */
    private function creerOuRealignerTrancheMois(
        FraisScolarite $frais,
        Carbon $mois,
        float $montantMensuel,
        AnneeScolaire $anneeScolaire
    ): ?TranchePaiement {
        $frais->loadMissing('tranchesPaiement');
        $mois = $mois->copy()->startOfMonth();
        $moisFormate = $mois->format('Y-m');

        $tranche = $frais->tranchesPaiement->first(
            fn (TranchePaiement $t) => Carbon::parse($t->date_echeance)->format('Y-m') === $moisFormate
        );
        if ($tranche) {
            return $tranche;
        }

        $numeroIdeal = $this->numeroTranchePourMoisAnneeScolaire($anneeScolaire, $mois);
        if ($numeroIdeal === null) {
            return null;
        }

        $trancheNumero = $frais->tranchesPaiement->firstWhere('numero_tranche', $numeroIdeal);
        if ($trancheNumero) {
            if ($this->trancheEstPayee($trancheNumero)) {
                $trancheNumero = null;
            } else {
                $trancheNumero->update(['date_echeance' => $mois->format('Y-m-d')]);

                return $trancheNumero->fresh();
            }
        }

        if (!$trancheNumero) {
            $numerosUtilises = $frais->tranchesPaiement->pluck('numero_tranche')->all();
            $numero = in_array($numeroIdeal, $numerosUtilises, true)
                ? (max($numerosUtilises ?: [0]) + 1)
                : $numeroIdeal;

            try {
                $nouvelleTranche = TranchePaiement::create([
                    'frais_scolarite_id' => $frais->id,
                    'numero_tranche' => $numero,
                    'montant_tranche' => $montantMensuel,
                    'date_echeance' => $mois->format('Y-m-d'),
                    'statut' => 'en_attente',
                    'montant_paye' => 0,
                ]);

                $frais->tranchesPaiement->push($nouvelleTranche);

                return $nouvelleTranche;
            } catch (\Exception $e) {
                \Log::warning('Impossible de créer la tranche mensuelle', [
                    'frais_id' => $frais->id,
                    'mois' => $moisFormate,
                    'numero' => $numero,
                    'erreur' => $e->getMessage(),
                ]);
            }
        }

        return null;
    }

    private function trancheEstPayee(TranchePaiement $tranche): bool
    {
        if ($tranche->statut === 'paye') {
            return true;
        }

        return (float) $tranche->montant_paye >= (float) $tranche->montant_tranche - 0.01;
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function getLignesEntreeDepuisTarif(Eleve $eleve, TarifClasse $tarif, Collection $lignesExistantes): Collection
    {
        $typesDeja = $lignesExistantes->pluck('type_frais')->all();
        $lignes = collect();

        if ($eleve->type_inscription === 'reinscription'
            && !in_array('reinscription', $typesDeja, true)
            && !$this->fraisExisteDeja($eleve->id, 'reinscription')) {
            $montant = $this->montantFraisReinscription($tarif);
            if ($montant > 0) {
                $lignes->push($this->formatLigneEntreeTarif('reinscription', $montant, 'Frais de réinscription'));
            }
        } elseif (in_array($eleve->type_inscription, ['nouvelle', 'transfert'], true)
            && !in_array('inscription', $typesDeja, true)
            && !$this->fraisExisteDeja($eleve->id, 'inscription')) {
            $montant = (float) $tarif->frais_inscription;
            if ($montant > 0) {
                $lignes->push($this->formatLigneEntreeTarif('inscription', $montant, 'Frais d\'inscription'));
            }
        }

        return $lignes;
    }

    private function formatLigneEntreeTarif(string $typeFrais, float $montant, string $libelle): array
    {
        return $this->formatLigne([
            'id' => 'tarif:' . $typeFrais,
            'source' => 'tarif',
            'type_frais' => $typeFrais,
            'mois' => now()->format('Y-m-d'),
            'libelle' => $libelle,
            'montant' => round($montant, 2),
            'montant_du_mois' => round($montant, 2),
            'partiel' => false,
            'tranche_id' => null,
            'frais_id' => null,
        ]);
    }

    private function estLigneFraisUnitaire(array $ligne): bool
    {
        if (($ligne['source'] ?? '') === 'frais') {
            return true;
        }

        return ($ligne['source'] ?? '') === 'tarif'
            && in_array($ligne['type_frais'] ?? '', array_merge(self::TYPES_ENTREE, self::TYPES_UNITAIRES), true);
    }

    private function rangTypeLigne(string $typeFrais): int
    {
        if (in_array($typeFrais, self::TYPES_ENTREE, true)) {
            return 0;
        }

        if (in_array($typeFrais, self::TYPES_UNITAIRES, true)) {
            return 1;
        }

        return 2;
    }

    private function resoudreFraisUnitaire(Eleve $eleve, ?TarifClasse $tarif, array $ligne): FraisScolarite
    {
        if (!empty($ligne['frais_id'])) {
            return FraisScolarite::findOrFail($ligne['frais_id']);
        }

        if (($ligne['source'] ?? '') === 'tarif' && $tarif) {
            $this->creerFraisEntreeInscription($eleve, $tarif, false, false);
            $anneeScolaire = $eleve->anneeScolaire ?? \App\Models\AnneeScolaire::anneeActive();
            if ($anneeScolaire) {
                $this->creerFraisUniquesDepuisTarif($eleve, $anneeScolaire, $tarif);
            }
        }

        $query = FraisScolarite::where('eleve_id', $eleve->id)
            ->whereIn('statut', ['en_attente', 'en_retard']);

        if (!empty($ligne['libelle'])) {
            $query->where('libelle', $ligne['libelle']);
        } else {
            $query->where('type_frais', $ligne['type_frais']);
        }

        return $query->firstOrFail();
    }

    /**
     * Inscription / réinscription en premier, puis les mois de scolarité chronologiques.
     *
     * @param  array<int, array<string, mixed>>  $lignes
     * @return array<int, array<string, mixed>>
     */
    private function ordonnerLignesPourPaiement(array $lignes): array
    {
        return collect($lignes)
            ->sortBy([
                fn (array $ligne) => $this->rangTypeLigne($ligne['type_frais'] ?? ''),
                ['mois', 'asc'],
                ['type_frais', 'asc'],
            ])
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $lignes
     * @return array<int, array<string, mixed>>
     */
    private function trierLignesDisponibles(Collection $lignes): array
    {
        return $this->ordonnerLignesPourPaiement($lignes->all());
    }

    private function assurerFrais(
        Eleve $eleve,
        AnneeScolaire $anneeScolaire,
        TarifClasse $tarif,
        string $typeFrais
    ): FraisScolarite {
        if (!in_array($typeFrais, self::TYPES_MENSUELS, true)) {
            $typeFrais = 'scolarite';
        }

        $frais = FraisScolarite::where('eleve_id', $eleve->id)
            ->where('type_frais', $typeFrais)
            ->where('statut', '!=', 'annule')
            ->first();

        if ($frais) {
            if ($frais->paiement_par_tranches && $frais->tranchesPaiement()->count() === 0) {
                $frais->creerTranchesPaiement();
                $frais->refresh();
            }

            return $frais;
        }

        $montantMensuel = $this->montantMensuelTarif($tarif, $typeFrais);
        $classeNom = $eleve->classe?->nom ?? 'Classe';
        $moisFacturation = $this->moisAnneeScolaireFacturation($anneeScolaire);
        $dateDebut = $moisFacturation->first()->copy();
        $dateFin = $moisFacturation->last()->copy();
        $nombreMois = $this->nombreMoisFacturation();

        $frais = FraisScolarite::create([
            'eleve_id' => $eleve->id,
            'libelle' => (self::LABELS_TYPE[$typeFrais] ?? ucfirst($typeFrais)) . ' - ' . $classeNom . ' - ' . $anneeScolaire->nom,
            'montant' => $montantMensuel * $nombreMois,
            'date_echeance' => $dateFin,
            'type_frais' => $typeFrais,
            'statut' => 'en_attente',
            'paiement_par_tranches' => true,
            'nombre_tranches' => $nombreMois,
            'montant_tranche' => $montantMensuel,
            'periode_tranche' => $tarif->periode_tranche ?? 'mensuel',
            'date_debut_tranches' => $dateDebut->format('Y-m-d'),
            'actif' => true,
        ]);

        $frais->creerTranchesPaiement();

        return $frais->fresh(['tranchesPaiement']);
    }

    private function assurerTrancheMois(
        FraisScolarite $frais,
        Carbon $mois,
        float $montantAttendu,
        AnneeScolaire $anneeScolaire
    ): TranchePaiement {
        $this->realignerTranchesSiNecessaire($frais, $anneeScolaire);

        $tranche = $this->creerOuRealignerTrancheMois($frais, $mois, $montantAttendu, $anneeScolaire);
        if (!$tranche) {
            throw new \RuntimeException('Impossible de créer la tranche pour le mois sélectionné.');
        }

        if ($this->trancheEstPayee($tranche)) {
            throw new \RuntimeException('La tranche du mois sélectionné est déjà payée.');
        }

        return $tranche;
    }

    /**
     * Réaligne les tranches sur le début de l'année scolaire si elles ont été créées
     * au mauvais mois (ex. date d'inscription) et qu'aucun paiement n'a été enregistré.
     */
    private function realignerTranchesSiNecessaire(FraisScolarite $frais, AnneeScolaire $anneeScolaire): void
    {
        if (!$frais->paiement_par_tranches || !$frais->nombre_tranches) {
            return;
        }

        $debutAnnee = $this->dateDebutTranches(null, $anneeScolaire);
        $debutFrais = Carbon::parse($frais->date_debut_tranches ?? $debutAnnee)->startOfMonth();

        if ($debutFrais->eq($debutAnnee)) {
            return;
        }

        $aDesPaiements = $frais->tranchesPaiement()->where('montant_paye', '>', 0)->exists()
            || $frais->paiements()->exists();

        if ($aDesPaiements) {
            return;
        }

        $frais->tranchesPaiement()->delete();
        $frais->update([
            'date_debut_tranches' => $debutAnnee->format('Y-m-d'),
            'nombre_tranches' => $this->nombreMoisFacturation(),
        ]);
        $frais->creerTranchesPaiement();
        $frais->unsetRelation('tranchesPaiement');
    }

    private function dateEcheanceTranche(Carbon $dateDebut, string $periode, int $numeroTranche): string
    {
        $date = $dateDebut->copy();

        return match ($periode) {
            'trimestriel' => $date->addMonths(($numeroTranche - 1) * 3)->toDateString(),
            'semestriel' => $date->addMonths(($numeroTranche - 1) * 6)->toDateString(),
            'annuel' => $date->addYears($numeroTranche - 1)->toDateString(),
            default => $date->addMonths($numeroTranche - 1)->toDateString(),
        };
    }

    private function getTarifClasse(Eleve $eleve, AnneeScolaire $anneeScolaire): ?TarifClasse
    {
        if (!$eleve->classe_id) {
            return null;
        }

        return TarifClasse::where('classe_id', $eleve->classe_id)
            ->where('annee_scolaire', $anneeScolaire->nom)
            ->where('actif', true)
            ->first()
            ?? TarifClasse::where('classe_id', $eleve->classe_id)
                ->where('actif', true)
                ->orderByDesc('id')
                ->first();
    }

    /** Date de début de la période de facturation = octobre de l'année scolaire. */
    private function dateDebutTranches(?FraisScolarite $frais, AnneeScolaire $anneeScolaire): Carbon
    {
        return $this->moisAnneeScolaireFacturation($anneeScolaire)->first()->copy();
    }

    private function nombreMoisFacturation(): int
    {
        return count(self::MOIS_FACTURATION_ANNEE);
    }

    /**
     * @return Collection<int, Carbon>
     */
    private function moisAnneeScolaireFacturation(AnneeScolaire $anneeScolaire): Collection
    {
        $anneeDebut = $this->anneeDebutFacturation($anneeScolaire);
        $anneeFin = $anneeDebut + 1;

        return collect(self::MOIS_FACTURATION_ANNEE)->map(
            fn (int $mois) => Carbon::create($mois >= 10 ? $anneeDebut : $anneeFin, $mois, 1)->startOfMonth()
        );
    }

    private function anneeDebutFacturation(AnneeScolaire $anneeScolaire): int
    {
        if (preg_match('#^(\d{4})\s*[-/]#', trim($anneeScolaire->nom), $matches)) {
            return (int) $matches[1];
        }

        $debut = Carbon::parse($anneeScolaire->date_debut);

        return $debut->month >= 10 ? $debut->year : $debut->year - 1;
    }

    private function numeroTranchePourMoisAnneeScolaire(AnneeScolaire $anneeScolaire, Carbon $mois): ?int
    {
        $cible = $mois->copy()->startOfMonth()->format('Y-m');

        foreach ($this->moisAnneeScolaireFacturation($anneeScolaire)->values() as $index => $periode) {
            if ($periode->format('Y-m') === $cible) {
                return $index + 1;
            }
        }

        return null;
    }

    /** @return Collection<int, Carbon> */
    private function moisPeriodeTranches(Carbon $dateDebut, int $nombreTranches): Collection
    {
        $debut = $dateDebut->copy()->startOfMonth();
        $mois = collect();

        for ($i = 0; $i < $nombreTranches; $i++) {
            $mois->push($debut->copy()->addMonths($i));
        }

        return $mois;
    }

    private function montantMensuelTarif(TarifClasse $tarif, string $type): float
    {
        return match ($type) {
            'scolarite' => (float) $tarif->frais_scolarite_mensuel,
            'cantine' => (float) $tarif->frais_cantine_mensuel,
            'transport' => (float) $tarif->frais_transport_mensuel,
            default => 0,
        };
    }

    /**
     * Calcule le montant de la remise sans limitation (permet remises > 100%)
     */
    private function calculerMontantRemise(float $sousTotal, string $remiseType, float $remiseValeur): float
    {
        if ($remiseValeur <= 0) {
            return 0;
        }

        // IMPORTANT : Ne plus limiter la remise au sous-total
        // Permet les remises > 100% (ex: 300 000 GNF de remise sur 240 000 GNF)
        if ($remiseType === 'pourcentage') {
            // Pourcentage : on peut dépasser 100%
            return round($sousTotal * $remiseValeur / 100, 2);
        }

        // Montant fixe : accepter n'importe quelle valeur (même > sous-total)
        return round($remiseValeur, 2);
    }

    private function nettoyerLibelleAffichage(?string $libelle): string
    {
        $libelle = trim((string) $libelle);

        return trim((string) preg_replace('/\s*\((?:reste|partiel)[^)]*\)/u', '', $libelle));
    }

    private function libelleLigne(string $typeFrais, Carbon $mois): string
    {
        $label = self::LABELS_TYPE[$typeFrais] ?? ucfirst($typeFrais);
        $nomsMois = [
            1 => 'Janvier', 2 => 'Février', 3 => 'Mars', 4 => 'Avril',
            5 => 'Mai', 6 => 'Juin', 7 => 'Juillet', 8 => 'Août',
            9 => 'Septembre', 10 => 'Octobre', 11 => 'Novembre', 12 => 'Décembre',
        ];

        return $label . ' — ' . ($nomsMois[(int) $mois->format('n')] ?? $mois->format('m')) . ' ' . $mois->format('Y');
    }

    private function ligneKey(string $typeFrais, Carbon $mois): string
    {
        return $typeFrais . ':' . $mois->format('Y-m');
    }

    private function formatLigne(array $ligne): array
    {
        return $ligne;
    }

    /**
     * Frais uniques impayés : inscription, réinscription, uniforme, etc.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function getLignesFraisUnitaires(Eleve $eleve): Collection
    {
        return FraisScolarite::where('eleve_id', $eleve->id)
            ->whereNotIn('type_frais', self::TYPES_MENSUELS)
            ->whereIn('statut', ['en_attente', 'en_retard'])
            ->get()
            ->map(function (FraisScolarite $frais) {
                $reste = round((float) $frais->montant_restant, 2);
                if ($reste <= 0) {
                    return null;
                }

                return $this->formatLigne([
                    'id' => 'frais:' . $frais->id,
                    'source' => 'frais',
                    'type_frais' => $frais->type_frais,
                    'mois' => ($frais->date_echeance ?? now())->format('Y-m-d'),
                    'libelle' => $frais->libelle,
                    'montant' => $reste,
                    'montant_du_mois' => $reste,
                    'partiel' => false,
                    'tranche_id' => null,
                    'frais_id' => $frais->id,
                ]);
            })
            ->filter()
            ->values();
    }

    private function creerFraisEntreeInscription(
        Eleve $eleve,
        TarifClasse $tarif,
        bool $gratuitInscription,
        bool $gratuitReinscription
    ): void {
        if ($eleve->type_inscription === 'reinscription') {
            if ($this->fraisExisteDeja($eleve->id, 'reinscription')) {
                return;
            }

            if ($gratuitReinscription) {
                FraisScolarite::create([
                    'eleve_id' => $eleve->id,
                    'libelle' => 'Frais de réinscription (GRATUIT)',
                    'montant' => 0,
                    'date_echeance' => now(),
                    'statut' => 'paye',
                    'type_frais' => 'reinscription',
                    'description' => 'Frais de réinscription GRATUIT pour l\'année scolaire',
                    'paiement_par_tranches' => false,
                    'actif' => true,
                ]);

                return;
            }

            $montant = $this->montantFraisReinscription($tarif);
            if ($montant <= 0) {
                return;
            }

            FraisScolarite::create([
                'eleve_id' => $eleve->id,
                'libelle' => 'Frais de réinscription',
                'montant' => $montant,
                'date_echeance' => now()->addDays(30),
                'statut' => 'en_attente',
                'type_frais' => 'reinscription',
                'description' => 'Frais de réinscription pour l\'année scolaire',
                'paiement_par_tranches' => false,
                'actif' => true,
            ]);

            return;
        }

        if (!in_array($eleve->type_inscription, ['nouvelle', 'transfert'], true)) {
            return;
        }

        if ($this->fraisExisteDeja($eleve->id, 'inscription')) {
            return;
        }

        if ((float) $tarif->frais_inscription <= 0 && !$gratuitInscription) {
            return;
        }

        $montant = $gratuitInscription ? 0 : (float) $tarif->frais_inscription;
        $statut = $gratuitInscription ? 'paye' : 'en_attente';

        FraisScolarite::create([
            'eleve_id' => $eleve->id,
            'libelle' => 'Frais d\'inscription' . ($gratuitInscription ? ' (GRATUIT)' : ''),
            'montant' => $montant,
            'date_echeance' => $gratuitInscription ? now() : now()->addDays(30),
            'statut' => $statut,
            'type_frais' => 'inscription',
            'description' => $gratuitInscription
                ? 'Frais d\'inscription GRATUIT pour l\'année scolaire'
                : 'Frais d\'inscription pour l\'année scolaire',
            'paiement_par_tranches' => false,
            'actif' => true,
        ]);
    }

    private function creerFraisUniquesDepuisTarif(
        Eleve $eleve,
        AnneeScolaire $anneeScolaire,
        TarifClasse $tarif
    ): void {
        $this->creerFraisUnique($eleve, $anneeScolaire, 'Frais d\'uniforme', (float) $tarif->frais_uniforme);
        $this->creerFraisUnique($eleve, $anneeScolaire, 'Frais de livres', (float) $tarif->frais_livres);
        $this->creerFraisUnique($eleve, $anneeScolaire, 'Autres frais', (float) $tarif->frais_autres);
    }

    private function creerFraisUnique(
        Eleve $eleve,
        AnneeScolaire $anneeScolaire,
        string $libelleBase,
        float $montant
    ): void {
        if ($montant <= 0) {
            return;
        }

        $libelle = $libelleBase . ' - ' . ($eleve->classe?->nom ?? 'Classe') . ' - ' . $anneeScolaire->nom;

        $dejaCree = FraisScolarite::where('eleve_id', $eleve->id)
            ->where('statut', '!=', 'annule')
            ->where('paiement_par_tranches', false)
            ->whereNotIn('type_frais', self::TYPES_MENSUELS)
            ->where(function ($query) use ($libelle, $libelleBase) {
                $query->where('libelle', $libelle)
                    ->orWhere('libelle', 'like', $libelleBase . '%');
            })
            ->exists();

        if ($dejaCree) {
            return;
        }

        FraisScolarite::create([
            'eleve_id' => $eleve->id,
            'libelle' => $libelle,
            'montant' => $montant,
            'date_echeance' => now()->addDays(30),
            'statut' => 'en_attente',
            'type_frais' => 'autre',
            'paiement_par_tranches' => false,
            'actif' => true,
        ]);
    }

    private function fraisExisteDeja(int $eleveId, string $typeFrais): bool
    {
        return FraisScolarite::where('eleve_id', $eleveId)
            ->where('type_frais', $typeFrais)
            ->where('statut', '!=', 'annule')
            ->exists();
    }

    /**
     * Montant des frais de réinscription (aligné sur l'affichage /tarifs).
     */
    private function montantFraisReinscription(TarifClasse $tarif): float
    {
        if ((float) $tarif->frais_reinscription > 0) {
            return (float) $tarif->frais_reinscription;
        }

        return round((float) $tarif->frais_inscription * 0.5, 2);
    }

    private function statutDepuisTotaux(array $totaux): string
    {
        if (!array_key_exists('reste_a_payer', $totaux)) {
            return 'payee';
        }

        return ((float) $totaux['reste_a_payer']) > 0.01 ? 'en_cours' : 'payee';
    }

    /**
     * Mois facturables de l'année scolaire (octobre → juin) pour les filtres UI.
     *
     * @return array<int, array{value: string, label: string}>
     */
    public function getMoisFacturationOptions(AnneeScolaire $anneeScolaire): array
    {
        return $this->moisAnneeScolaireFacturation($anneeScolaire)
            ->map(fn (Carbon $mois) => [
                'value' => $mois->format('Y-m'),
                'label' => $this->libelleMoisCourt($mois),
            ])
            ->values()
            ->all();
    }

    /**
     * Élèves ayant au moins un mois impayé parmi la sélection.
     * Lecture seule : cash réel + remises facture, tous types mensuels (scolarité, cantine, transport).
     *
     * @param  array<string>  $moisYm  Format Y-m (ex. 2025-10)
     * @param  string|null  $typeFrais  Conservé pour compatibilité, ignoré : tous les types sont vérifiés.
     */
    public function rechercherElevesImpayes(
        AnneeScolaire $anneeScolaire,
        array $moisYm,
        ?int $classeId = null,
        ?string $typeFrais = null
    ): Collection {
        if ($moisYm === []) {
            return collect();
        }

        $moisCibles = collect($moisYm)
            ->map(fn (string $m) => Carbon::parse($m . '-01')->startOfMonth())
            ->unique(fn (Carbon $mois) => $mois->format('Y-m'))
            ->sortBy(fn (Carbon $mois) => $mois->format('Y-m'))
            ->values();

        if ($moisCibles->isEmpty()) {
            return collect();
        }

        $query = Eleve::with(['utilisateur', 'classe'])
            ->where('annee_scolaire_id', $anneeScolaire->id)
            ->where('actif', true)
            ->where('exempte_frais', false);

        if ($classeId) {
            $query->where('classe_id', $classeId);
        }

        $eleves = $query->get();
        if ($eleves->isEmpty()) {
            return collect();
        }

        $fraisParEleve = FraisScolarite::query()
            ->whereIn('eleve_id', $eleves->pluck('id'))
            ->whereIn('type_frais', self::TYPES_MENSUELS)
            ->where('statut', '!=', 'annule')
            ->with(['tranchesPaiement.paiements'])
            ->get()
            ->groupBy('eleve_id');

        $trancheIds = $fraisParEleve
            ->flatten()
            ->pluck('tranchesPaiement')
            ->flatten()
            ->pluck('id')
            ->filter()
            ->all();

        $remisesParTranche = $this->mapRemisesParTranche($trancheIds);

        $tarifs = TarifClasse::query()
            ->whereIn('classe_id', $eleves->pluck('classe_id')->unique()->filter())
            ->where('actif', true)
            ->get();
        $tarifsAnnee = $tarifs
            ->where('annee_scolaire', $anneeScolaire->nom)
            ->keyBy('classe_id');
        $tarifsFallback = $tarifs
            ->groupBy('classe_id')
            ->map(fn (Collection $groupe) => $groupe->sortByDesc('id')->first());

        $facturesEnCoursParEleve = Facture::query()
            ->whereIn('eleve_id', $eleves->pluck('id'))
            ->where('statut', 'en_cours')
            ->with('lignes')
            ->get()
            ->groupBy('eleve_id');

        $resultats = collect();

        foreach ($eleves as $eleve) {
            $tarif = $tarifsAnnee->get($eleve->classe_id) ?? $tarifsFallback->get($eleve->classe_id);
            $fraisParType = ($fraisParEleve->get($eleve->id) ?? collect())->keyBy('type_frais');

            $aUnTarifMensuel = $tarif && collect(self::TYPES_MENSUELS)->contains(
                fn (string $type) => $this->montantMensuelTarif($tarif, $type) > 0.01
            );
            if (!$aUnTarifMensuel && $fraisParType->isEmpty()) {
                continue;
            }

            $moisImpayes = collect();

            foreach ($moisCibles as $mois) {
                $resteMois = 0.0;
                $typesImpayes = [];
                $trancheIdsMois = [];
                $partiel = false;

                foreach (self::TYPES_MENSUELS as $type) {
                    $montantTarif = $tarif ? $this->montantMensuelTarif($tarif, $type) : 0.0;
                    $tranches = $fraisParType->get($type)?->tranchesPaiement ?? collect();
                    $tranche = $this->trouverTranchePourMoisRapport($tranches, $mois, $anneeScolaire);

                    if ($tranche) {
                        if ($tranche->statut === 'paye') {
                            continue;
                        }

                        $cashPaiements = round((float) $tranche->paiements->sum('montant_paye'), 2);
                        $cash = $cashPaiements > 0.01
                            ? $cashPaiements
                            : round((float) $tranche->montant_paye, 2);
                        $remise = round((float) ($remisesParTranche[(int) $tranche->id] ?? 0), 2);
                        $reste = max(0, round((float) $tranche->montant_tranche - $cash - $remise, 2));
                        if ($reste <= 0.01) {
                            continue;
                        }

                        $resteMois += $reste;
                        $typesImpayes[] = $type;
                        $trancheIdsMois[] = (int) $tranche->id;
                        if ($cash + $remise > 0.01) {
                            $partiel = true;
                        }

                        continue;
                    }

                    // Scolarité obligatoire : mois sans tranche = impayé si tarif.
                    // Transport / cantine : uniquement si l'élève a déjà ce frais (pas d'imputation tarif).
                    if ($type === 'scolarite' && $montantTarif > 0.01) {
                        $resteMois += round($montantTarif, 2);
                        $typesImpayes[] = $type;
                    }
                }

                if ($resteMois <= 0.01) {
                    continue;
                }

                $libelleMois = self::formatLibelleMois($mois);
                $libellesTypes = collect($typesImpayes)
                    ->map(fn (string $type) => self::LABELS_TYPE[$type] ?? $type)
                    ->implode(', ');

                $moisImpayes->push([
                    'mois' => $mois->format('Y-m'),
                    'libelle_mois' => $libelleMois,
                    'libelle' => $libellesTypes !== '' ? $libelleMois . ' (' . $libellesTypes . ')' : $libelleMois,
                    'montant' => round($resteMois, 2),
                    'partiel' => $partiel,
                    'types' => $typesImpayes,
                    'tranche_ids' => $trancheIdsMois,
                ]);
            }

            $moisImpayes = $this->regrouperRestesFacture(
                $moisImpayes,
                $facturesEnCoursParEleve->get($eleve->id) ?? collect()
            );

            if ($moisImpayes->isEmpty()) {
                continue;
            }

            $resultats->push([
                'eleve' => $eleve,
                'classe' => $eleve->classe,
                'mois_impayes' => $moisImpayes->values(),
                'nombre_mois' => $moisImpayes->count(),
                'total_du' => round($moisImpayes->sum('montant'), 2),
            ]);
        }

        return $resultats->sortBy(function (array $item) {
            $u = $item['eleve']->utilisateur;

            return mb_strtolower(trim(($u->nom ?? '') . ' ' . ($u->prenom ?? '')));
        })->values();
    }

    /**
     * Mois déjà cochés sur une facture en cours → une entrée « Reste de la facture ».
     *
     * @param  Collection<int, array<string, mixed>>  $moisImpayes
     * @param  Collection<int, Facture>  $facturesEnCours
     * @return Collection<int, array<string, mixed>>
     */
    private function regrouperRestesFacture(Collection $moisImpayes, Collection $facturesEnCours): Collection
    {
        if ($moisImpayes->isEmpty() || $facturesEnCours->isEmpty()) {
            return $moisImpayes->values();
        }

        $indexFactures = [];
        foreach ($facturesEnCours as $facture) {
            $moisFacture = [];
            $tranchesFacture = [];
            foreach ($facture->lignes as $ligne) {
                if (!in_array((string) $ligne->type_frais, self::TYPES_MENSUELS, true)) {
                    continue;
                }
                if ($ligne->mois) {
                    $moisFacture[] = Carbon::parse($ligne->mois)->format('Y-m');
                }
                if ($ligne->tranche_paiement_id) {
                    $tranchesFacture[] = (int) $ligne->tranche_paiement_id;
                }
            }
            $indexFactures[(int) $facture->id] = [
                'mois' => array_values(array_unique($moisFacture)),
                'tranches' => array_values(array_unique($tranchesFacture)),
            ];
        }

        $groupes = [];
        foreach ($moisImpayes as $item) {
            $factureId = $this->factureEnCoursPourMoisImpaye($item, $indexFactures);
            if ($factureId !== null) {
                $groupes[$factureId][] = $item;
            }
        }

        if ($groupes === []) {
            return $moisImpayes->values();
        }

        $facturesEmises = [];
        $resultat = collect();

        foreach ($moisImpayes as $item) {
            $factureId = $this->factureEnCoursPourMoisImpaye($item, $indexFactures);
            if ($factureId === null) {
                $resultat->push($item);
                continue;
            }

            if (isset($facturesEmises[$factureId])) {
                continue;
            }
            $facturesEmises[$factureId] = true;

            $itemsGroupe = $groupes[$factureId];
            $moisSources = collect($itemsGroupe)
                ->pluck('mois')
                ->filter()
                ->unique()
                ->values()
                ->all();
            $types = collect($itemsGroupe)
                ->pluck('types')
                ->flatten()
                ->filter()
                ->unique()
                ->values()
                ->all();

            $resultat->push([
                'mois' => $moisSources[0] ?? ($item['mois'] ?? null),
                'libelle_mois' => 'Reste de la facture',
                'libelle' => 'Reste de la facture',
                'montant' => round(collect($itemsGroupe)->sum('montant'), 2),
                'partiel' => collect($itemsGroupe)->contains(fn (array $ligne) => !empty($ligne['partiel'])),
                'types' => $types,
                'est_reste_facture' => true,
                'mois_sources' => $moisSources,
            ]);
        }

        return $resultat->values();
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<int, array{mois: array<int, string>, tranches: array<int, int>}>  $indexFactures
     */
    private function factureEnCoursPourMoisImpaye(array $item, array $indexFactures): ?int
    {
        $mois = $item['mois'] ?? null;
        $trancheIds = array_map('intval', $item['tranche_ids'] ?? []);

        foreach ($indexFactures as $factureId => $index) {
            if ($mois && in_array($mois, $index['mois'], true)) {
                return (int) $factureId;
            }
            if ($trancheIds !== [] && array_intersect($trancheIds, $index['tranches']) !== []) {
                return (int) $factureId;
            }
        }

        return null;
    }

    /**
     * @param  Collection<int, TranchePaiement>  $tranches
     */
    private function trouverTranchePourMoisRapport(
        Collection $tranches,
        Carbon $mois,
        AnneeScolaire $anneeScolaire
    ): ?TranchePaiement {
        $cible = $mois->copy()->startOfMonth()->format('Y-m');

        $parEcheance = $tranches->first(
            fn (TranchePaiement $t) => Carbon::parse($t->date_echeance)->format('Y-m') === $cible
        );
        if ($parEcheance) {
            return $parEcheance;
        }

        $numero = $this->numeroTranchePourMoisAnneeScolaire($anneeScolaire, $mois);
        if ($numero === null) {
            return null;
        }

        return $tranches->first(
            fn (TranchePaiement $t) => (int) $t->numero_tranche === $numero
        );
    }

    public static function formatLibelleMois(Carbon $mois): string
    {
        $nomsMois = [
            1 => 'Janvier', 2 => 'Février', 3 => 'Mars', 4 => 'Avril',
            5 => 'Mai', 6 => 'Juin', 7 => 'Juillet', 8 => 'Août',
            9 => 'Septembre', 10 => 'Octobre', 11 => 'Novembre', 12 => 'Décembre',
        ];

        return ($nomsMois[(int) $mois->format('n')] ?? $mois->format('m')) . ' ' . $mois->format('Y');
    }

    private function libelleMoisCourt(Carbon $mois): string
    {
        return self::formatLibelleMois($mois);
    }

    /**
     * Réconcilie toutes les tranches d'un frais (remises facture incluses).
     */
    public function reconcilierTranchesFrais(FraisScolarite $frais): void
    {
        $frais->loadMissing('tranchesPaiement');

        foreach ($frais->tranchesPaiement as $tranche) {
            $this->reconcilierTrancheSiSoldée($tranche);
        }
    }

    /**
     * Remises (lignes + reliquat d'en-tête) par tranche, factures payées ou en cours.
     *
     * @param  array<int, int|string>  $trancheIds
     * @return array<int, float>
     */
    private function mapRemisesParTranche(array $trancheIds): array
    {
        $trancheIds = array_values(array_unique(array_filter($trancheIds)));
        if ($trancheIds === []) {
            return [];
        }

        $lignes = FactureLigne::query()
            ->whereIn('tranche_paiement_id', $trancheIds)
            ->whereHas('facture', fn ($q) => $q->whereIn('statut', ['payee', 'en_cours']))
            ->with(['facture.lignes'])
            ->get();

        $map = [];
        foreach ($lignes as $ligne) {
            $tid = (int) $ligne->tranche_paiement_id;
            $map[$tid] = round(($map[$tid] ?? 0) + max(0, (float) $ligne->montant_remise), 2);
        }

        foreach ($lignes->groupBy('facture_id') as $groupe) {
            $facture = $groupe->first()?->facture;
            if (!$facture) {
                continue;
            }

            $allouee = round((float) $facture->lignes->sum(
                fn (FactureLigne $l) => max(0, (float) $l->montant_remise)
            ), 2);
            $disponible = max(0, round((float) $facture->montant_remise - $allouee, 2));
            if ($disponible <= 0.01) {
                continue;
            }

            foreach ($groupe as $ligne) {
                if ($disponible <= 0.01) {
                    break;
                }
                $tid = (int) $ligne->tranche_paiement_id;
                if ($tid <= 0) {
                    continue;
                }
                $dejaCouvert = round((float) $ligne->montant_net + (float) $ligne->montant_remise, 2);
                $manqueLigne = max(0, round((float) $ligne->montant_brut - $dejaCouvert, 2));
                if ($manqueLigne <= 0.01) {
                    continue;
                }
                $part = min($disponible, $manqueLigne);
                $map[$tid] = round(($map[$tid] ?? 0) + $part, 2);
                $disponible = round($disponible - $part, 2);
            }

            if ($disponible > 0.01) {
                $premiere = $groupe->first(fn (FactureLigne $l) => (int) $l->tranche_paiement_id > 0);
                if ($premiere) {
                    $tid = (int) $premiere->tranche_paiement_id;
                    $map[$tid] = round(($map[$tid] ?? 0) + $disponible, 2);
                }
            }
        }

        return $map;
    }

    /**
     * Reste dû sur une tranche en tenant compte des remises (factures payées et en cours).
     */
    public function resteEffectifTranche(TranchePaiement $tranche): float
    {
        $montantTranche = (float) $tranche->montant_tranche;
        $montantPaye = (float) $tranche->montant_paye;

        $remiseFacture = (float) FactureLigne::query()
            ->where('tranche_paiement_id', $tranche->id)
            ->whereHas('facture', fn ($q) => $q->whereIn('statut', ['payee', 'en_cours']))
            ->sum('montant_remise');

        $remiseFacture += $this->remiseGlobaleFactureSurTranche($tranche);

        return max(0, round($montantTranche - $montantPaye - $remiseFacture, 2));
    }

    /**
     * Remise globale de facture non ventilée sur les lignes (anciennes factures ou paiement partiel FIFO).
     */
    private function remiseGlobaleFactureSurTranche(TranchePaiement $tranche): float
    {
        $lignes = FactureLigne::query()
            ->where('tranche_paiement_id', $tranche->id)
            ->whereHas('facture', fn ($q) => $q->whereIn('statut', ['payee', 'en_cours'])->where('montant_remise', '>', 0))
            ->with('facture.lignes')
            ->get();

        $total = 0.0;

        foreach ($lignes->groupBy('facture_id') as $groupe) {
            $facture = $groupe->first()->facture;
            if (!$facture) {
                continue;
            }

            $alloueeSurFacture = $facture->lignes->sum(
                fn (FactureLigne $l) => max(0, round((float) $l->montant_remise, 2))
            );
            $disponible = max(0, round((float) $facture->montant_remise - $alloueeSurFacture, 2));

            if ($disponible <= 0) {
                continue;
            }

            $ligneTranche = $groupe->first();
            $brutMois = (float) $tranche->montant_tranche;
            $netVerse = (float) $ligneTranche->montant_net;

            if ($netVerse + 0.01 >= $brutMois) {
                continue;
            }

            $manque = round($brutMois - (float) $tranche->montant_paye, 2);
            if ($manque <= 0) {
                continue;
            }

            $total += min($disponible, $manque);
        }

        return round($total, 2);
    }

    /**
     * Corrige les tranches soldées via facture (remise incluse) mais encore marquées partielles.
     */
    public function reconcilierTrancheSiSoldée(TranchePaiement $tranche): TranchePaiement
    {
        if ($tranche->statut === 'paye') {
            return $tranche;
        }

        $reste = $this->resteEffectifTranche($tranche);
        if ($reste > 0.01) {
            return $tranche;
        }

        $tranche->update([
            'statut' => 'paye',
            'montant_paye' => $tranche->montant_tranche,
        ]);

        return $tranche->fresh();
    }
}
