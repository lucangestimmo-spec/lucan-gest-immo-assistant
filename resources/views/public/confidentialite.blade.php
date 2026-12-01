@extends('public.layout')

@section('title', 'Règles de confidentialité')

@section('content')
    <h1>Règles de confidentialité</h1>
    <p>Dernière mise à jour : 1<sup>er</sup> décembre 2026.</p>
    <p>
        Lucan Assistant est un outil interne de la SARL Lucan Horizon, qui en est responsable.
        Ces règles décrivent l'usage qu'il fait des données de Google.
    </p>

    <h2>Données Google utilisées</h2>
    <ul>
        <li>
            <strong>Les fichiers créés par l'application</strong>, grâce à l'autorisation
            <code>drive.file</code> : le tableau Google Sheets « Veille entreprises ». L'application
            ne voit ni ne modifie aucun autre fichier du Google Drive.
        </li>
        <li>
            <strong>L'adresse e-mail du compte Google</strong>, lue au moment de l'autorisation.
        </li>
    </ul>

    <h2>Pourquoi</h2>
    <ul>
        <li>Le tableau sert à présenter la veille sur les entreprises à reprendre : l'application y écrit et met à jour ses lignes.</li>
        <li>L'adresse e-mail sert seulement à vérifier que l'autorisation vient du compte de la société. Tout autre compte est refusé.</li>
    </ul>

    <h2>Conservation et sécurité</h2>
    <ul>
        <li>Le jeton d'accès donné par Google est conservé chiffré sur le serveur de l'application. Il n'est jamais affiché ni journalisé.</li>
        <li>Les données restent conservées tant que l'autorisation est active.</li>
        <li>
            L'autorisation peut être retirée à tout moment sur
            <a href="https://myaccount.google.com/permissions">myaccount.google.com/permissions</a>.
            Sur simple demande, le jeton conservé est supprimé.
        </li>
    </ul>

    <h2>Pas de partage</h2>
    <p>
        Les données Google ne sont ni vendues, ni partagées avec des tiers, ni utilisées pour de la
        publicité. Elles ne sont transmises à aucun service d'intelligence artificielle. L'usage des
        données reçues des API Google respecte les
        <a href="https://developers.google.com/terms/api-services-user-data-policy">règles Google sur les données utilisateur des services d'API</a>,
        y compris les exigences d'utilisation limitée (« Limited Use »).
    </p>

    <h2>Contact</h2>
    <p>
        Pour toute question ou demande de suppression :
        <a href="mailto:guillaume.lucan.immo@gmail.com">guillaume.lucan.immo@gmail.com</a>.
    </p>
@endsection
