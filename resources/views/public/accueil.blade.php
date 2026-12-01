@extends('public.layout')

@section('title', 'Accueil')

@section('content')
    <h1>Lucan Assistant</h1>
    <p>Outil interne de la SARL Lucan Horizon.</p>
    <p>
        Lucan Assistant aide le gérant de la société dans son travail quotidien : tri des messages,
        suivi des dossiers et veille sur les entreprises à reprendre. Il n'est pas ouvert au public
        et ne propose aucun compte utilisateur.
    </p>
    <p>
        Avec l'accord du compte Google de la société, il tient à jour un tableau Google Sheets de
        veille qu'il a lui-même créé. Il n'accède à aucun autre fichier du Google Drive.
    </p>
    <p><a href="{{ route('confidentialite') }}">Règles de confidentialité</a></p>
@endsection
