@extends('layouts.app')

@section('title', 'Sélection - Fiche de Notes')

@section('content')
<div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-3 border-bottom">
    <h1 class="h2">
        <i class="fas fa-file-alt me-2"></i>
        Fiche de Notes - Sélection
    </h1>
</div>

<div class="row">
    <div class="col-md-8 col-lg-6">
        <div class="card">
            <div class="card-header">
                <h5 class="mb-0">
                    <i class="fas fa-filter me-2"></i>
                    Sélectionner la classe
                </h5>
            </div>
            <div class="card-body">
                <form action="{{ url('/notes/fiche') }}" method="GET" id="ficheForm">
                    <div class="mb-3">
                        <label for="classe" class="form-label">
                            <i class="fas fa-users me-1"></i>
                            Classe <span class="text-danger">*</span>
                        </label>
                        <select name="classe" id="classe" class="form-select" required>
                            <option value="">-- Sélectionner une classe --</option>
                            @foreach($classes as $classe)
                                <option value="{{ $classe->id }}">{{ $classe->nom }}</option>
                            @endforeach
                        </select>
                        @if($anneeScolaireActive)
                            <small class="text-muted">Année scolaire : {{ $anneeScolaireActive->nom }}</small>
                        @endif
                    </div>

                    <p class="text-muted small mb-3">
                        La fiche s’imprime en A4 portrait. L’enseignant y inscrit à la main le trimestre, la matière, son nom et les mois.
                    </p>

                    <button type="submit" class="btn btn-primary">
                        <i class="fas fa-file-alt me-2"></i>
                        Générer la Fiche de Notes
                    </button>
                    <a href="{{ route('notes.index') }}" class="btn btn-secondary">
                        <i class="fas fa-arrow-left me-2"></i>
                        Retour
                    </a>
                </form>
            </div>
        </div>
    </div>
</div>

@push('scripts')
<script>
document.getElementById('ficheForm').addEventListener('submit', function(e) {
    e.preventDefault();
    const classe = document.getElementById('classe').value;
    if (!classe) {
        alert('Veuillez sélectionner une classe.');
        return;
    }
    window.location.href = "{{ url('/notes/fiche') }}/" + classe;
});
</script>
@endpush
@endsection
