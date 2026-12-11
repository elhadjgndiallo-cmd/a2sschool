<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Fiche de Notes - {{ $classe->nom }}</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        @page {
            size: A4 portrait;
            margin: 10mm;
        }

        @media print {
            * {
                -webkit-print-color-adjust: exact !important;
                print-color-adjust: exact !important;
            }
            .no-print { display: none !important; }
            body {
                margin: 0;
                padding: 0;
                background: white !important;
            }
            .page-break { page-break-before: always; }
            html, body {
                width: 210mm;
            }
            .container-print {
                width: 100%;
                max-width: 100%;
                margin: 0;
                padding: 0;
                box-shadow: none;
            }
        }

        body {
            font-family: Arial, Helvetica, sans-serif;
            font-size: 12pt;
            margin: 0;
            padding: 12px;
            background: #f5f5f5;
        }

        .container-print {
            background: white;
            padding: 12px;
            box-shadow: 0 0 10px rgba(0,0,0,0.1);
        }

        .header {
            text-align: center;
            margin-bottom: 8px;
            padding-bottom: 6px;
            border-bottom: 2px solid #1e3a8a;
        }

        .header-top {
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .header-logo-left,
        .header-logo-right {
            flex-shrink: 0;
            width: 62px;
        }

        .header-content-center {
            flex: 1;
            text-align: center;
            margin: 0 10px;
        }

        .header h1 {
            font-size: 13pt;
            font-weight: bold;
            margin: 2px 0;
            text-transform: uppercase;
            letter-spacing: 1px;
            color: #1e3a8a;
        }

        .header h2 {
            font-size: 11pt;
            font-weight: bold;
            margin: 2px 0;
            color: #1e3a8a;
        }

        .header h3 {
            font-size: 12pt;
            margin: 3px 0 0;
            font-weight: bold;
            color: #1e3a8a;
        }

        .school-logo {
            width: 58px;
            height: 58px;
            border-radius: 50%;
            border: 2px solid #1e3a8a;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #fff;
            overflow: hidden;
        }

        .school-logo img {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }

        .school-logo-text {
            font-size: 8pt;
            font-weight: bold;
            color: #1e3a8a;
            line-height: 1.15;
            text-align: center;
        }

        .school-phone {
            font-size: 10pt;
            margin-top: 2px;
            font-weight: bold;
            color: #1e3a8a;
        }

        .doc-title {
            font-size: 13pt;
            font-weight: bold;
            text-align: center;
            margin: 8px 0 6px;
            padding: 5px 8px;
            background: #1e3a8a;
            color: white;
            text-transform: uppercase;
        }

        .meta {
            font-size: 12pt;
            margin-bottom: 8px;
            line-height: 1.7;
        }

        .meta-row {
            display: flex;
            justify-content: space-between;
            gap: 12px;
            margin-bottom: 2px;
        }

        .meta-item {
            flex: 1;
        }

        .dotted {
            display: inline-block;
            border-bottom: 1px dotted #222;
            min-width: 70px;
            height: 16px;
            vertical-align: baseline;
        }

        .dotted-lg {
            min-width: 160px;
        }

        .dotted-md {
            min-width: 110px;
        }

        table.fiche {
            width: 100%;
            border-collapse: collapse;
            font-size: 12pt;
            table-layout: fixed;
        }

        table.fiche thead th {
            background: #1e3a8a;
            color: white;
            padding: 6px 4px;
            text-align: center;
            border: 1px solid #000;
            font-weight: bold;
            font-size: 12pt;
            vertical-align: middle;
        }

        table.fiche thead th.col-mois {
            height: 32px;
            background: #fff;
            color: #000;
            font-weight: normal;
        }

        table.fiche tbody td {
            padding: 5px 4px;
            border: 1px solid #000;
            text-align: center;
            font-size: 12pt;
            height: 26px;
            vertical-align: middle;
        }

        table.fiche tbody tr:nth-child(even) {
            background-color: #f8f9fa;
        }

        .col-mat { width: 12%; }
        .col-nom { width: 16%; }
        .col-pre { width: 34%; }
        .col-mois { width: 9%; }
        .col-compo { width: 11%; }

        table.fiche thead th.col-mat,
        table.fiche thead th.col-nom,
        table.fiche thead th.col-pre,
        table.fiche tbody td.col-mat,
        table.fiche tbody td.nom,
        table.fiche tbody td.prenom {
            text-align: left;
            padding-left: 8px;
        }

        .no-print {
            margin-bottom: 16px;
            padding: 12px 15px;
            background: #f8f9fa;
            border-radius: 5px;
        }
    </style>
</head>
<body>
    <div class="no-print">
        <div class="d-flex justify-content-between align-items-center mb-3">
            <h2 class="mb-0"><i class="fas fa-file-alt me-2"></i>Fiche de Notes — {{ $classe->nom }}</h2>
            <div>
                <button onclick="window.print()" class="btn btn-primary me-2">
                    <i class="fas fa-print me-2"></i>Imprimer
                </button>
                <a href="{{ route('notes.fiche.selection') }}" class="btn btn-secondary">
                    <i class="fas fa-arrow-left me-2"></i>Retour
                </a>
            </div>
        </div>
    </div>

    @php
        $pages = $elevesParPage && $elevesParPage->count() > 0 ? $elevesParPage : collect([collect()]);
    @endphp

    @foreach($pages as $pageIndex => $pageEleves)
        @if($pageIndex > 0)
            <div class="page-break"></div>
        @endif

        <div class="container-print">
            <div class="header">
                <div class="header-top">
                    <div class="header-logo-left">
                        <div class="school-logo">
                            @if($etablissement && $etablissement->logo)
                                <img src="{{ asset('storage/' . $etablissement->logo) }}" alt="Logo">
                            @else
                                <div class="school-logo-text">CS</div>
                            @endif
                        </div>
                    </div>
                    <div class="header-content-center">
                        <h1>REPUBLIQUE DE GUINEE</h1>
                        <h2>Travail - Justice - Solidarité</h2>
                        <h3>{{ strtoupper($etablissement->nom ?? 'COMPLEXE SCOLAIRE') }}</h3>
                        @if($etablissement && $etablissement->telephone)
                            <div class="school-phone">{{ $etablissement->telephone }}</div>
                        @endif
                    </div>
                    <div class="header-logo-right">
                        <div class="school-logo">
                            @if($etablissement && $etablissement->logo)
                                <img src="{{ asset('storage/' . $etablissement->logo) }}" alt="Logo">
                            @else
                                <div class="school-logo-text">CS</div>
                            @endif
                        </div>
                    </div>
                </div>
            </div>

            <div class="doc-title">
                Fiche de notes
                @if($pages->count() > 1)
                    — Page {{ $pageIndex + 1 }}/{{ $pages->count() }}
                @endif
            </div>

            <div class="meta">
                <div class="meta-row">
                    <div class="meta-item">
                        <strong>Classe :</strong> {{ $classe->nom }}
                    </div>
                    <div class="meta-item">
                        <strong>Année scolaire :</strong> {{ $anneeScolaireActive->nom ?? '' }}
                    </div>
                    <div class="meta-item">
                        <strong>Trimestre</strong> <span class="dotted dotted-md"></span>
                    </div>
                </div>
                <div class="meta-row">
                    <div class="meta-item">
                        <strong>Matière :</strong> <span class="dotted dotted-lg"></span>
                    </div>
                    <div class="meta-item" style="flex: 1.3;">
                        <strong>Enseignant :</strong> <span class="dotted dotted-lg"></span>
                    </div>
                </div>
            </div>

            <table class="fiche">
                <thead>
                    <tr>
                        <th class="col-mat">Matricule</th>
                        <th class="col-nom">Nom</th>
                        <th class="col-pre">Prénom</th>
                        <th class="col-mois"></th>
                        <th class="col-mois"></th>
                        <th class="col-mois"></th>
                        <th class="col-compo">Note compo</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($pageEleves as $eleve)
                        <tr>
                            <td class="col-mat">{{ $eleve->numero_etudiant ?? '-' }}</td>
                            <td class="nom">{{ strtoupper($eleve->utilisateur->nom ?? '') }}</td>
                            <td class="prenom">{{ ucfirst($eleve->utilisateur->prenom ?? '') }}</td>
                            <td class="col-mois"></td>
                            <td class="col-mois"></td>
                            <td class="col-mois"></td>
                            <td class="col-compo"></td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7">Aucun élève trouvé dans cette classe.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    @endforeach
</body>
</html>
