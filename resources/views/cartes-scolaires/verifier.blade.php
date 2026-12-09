<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Vérification de carte scolaire</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body { background: #f4f1e8; }
        .verify-card { max-width: 520px; }
        .school-name { font-size: 1.05rem; font-weight: 800; letter-spacing: .02em; }
    </style>
</head>
<body class="py-4">
    @php
        $school = \App\Helpers\SchoolHelper::getSchoolInfo();
        $schoolAdresse = trim((string) ($school?->adresse ?? ''));
        $schoolTel = trim((string) ($school?->telephone ?? ''));
        $eleve = $carte?->eleve;
        $user = $eleve?->utilisateur;
        $valide = $carte && $carte->est_valide;
    @endphp
    <div class="container d-flex justify-content-center">
        <div class="card verify-card shadow-sm w-100">
            <div class="card-header text-center bg-dark text-white">
                <div class="school-name">{{ $school?->nom ?? 'École' }}</div>
                <small>Vérification de carte scolaire</small>
                @if($schoolAdresse !== '')
                    <div class="small mt-2 mb-0">{{ $schoolAdresse }}</div>
                @endif
                @if($schoolTel !== '')
                    <div class="small mb-0">Tél : {{ $schoolTel }}</div>
                @endif
            </div>
            <div class="card-body">
                @if(!$carte)
                    <div class="alert alert-danger mb-0">Cette carte scolaire est introuvable.</div>
                @else
                    @if($valide)
                        <div class="alert alert-success">Carte authentique et valide.</div>
                    @else
                        <div class="alert alert-warning">Carte reconnue, mais {{ strtolower($carte->statut_libelle) }}.</div>
                    @endif

                    <table class="table table-bordered mb-0">
                        <tr>
                            <th>Adresse de l'école</th>
                            <td>{{ $schoolAdresse !== '' ? $schoolAdresse : '—' }}</td>
                        </tr>
                        <tr>
                            <th>Tél. école</th>
                            <td>
                                @if($schoolTel !== '')
                                    <a href="tel:{{ $schoolTel }}">{{ $schoolTel }}</a>
                                @else
                                    —
                                @endif
                            </td>
                        </tr>
                        <tr>
                            <th>N° carte</th>
                            <td>{{ $carte->numero_carte }}</td>
                        </tr>
                        <tr>
                            <th>Élève</th>
                            <td>{{ strtoupper(trim(($user->prenom ?? '') . ' ' . ($user->nom ?? ''))) ?: '—' }}</td>
                        </tr>
                        <tr>
                            <th>Matricule</th>
                            <td>{{ $eleve->numero_etudiant ?? '—' }}</td>
                        </tr>
                        <tr>
                            <th>Classe</th>
                            <td>{{ $eleve->classe->nom ?? '—' }}</td>
                        </tr>
                        <tr>
                            <th>Statut</th>
                            <td>{{ $carte->statut_libelle }}</td>
                        </tr>
                        <tr>
                            <th>Émise le</th>
                            <td>{{ $carte->date_emission?->format('d/m/Y') ?? '—' }}</td>
                        </tr>
                        <tr>
                            <th>Valide jusqu’au</th>
                            <td>{{ $carte->date_expiration?->format('d/m/Y') ?? '—' }}</td>
                        </tr>
                    </table>
                @endif
            </div>
        </div>
    </div>
</body>
</html>
