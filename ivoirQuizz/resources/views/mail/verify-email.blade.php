<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <meta name="supported-color-schemes" content="light">
    <title>Vérifiez votre adresse email IvoirQuizz</title>
    <style>
        @media only screen and (max-width: 620px) {
            .email-shell { width: 100% !important; }
            .email-card { padding: 30px 22px !important; }
            .email-header { padding: 30px 22px 26px !important; }
            .email-title { font-size: 27px !important; line-height: 34px !important; }
            .email-button { display: block !important; text-align: center !important; }
        }
    </style>
</head>
<body style="margin:0; padding:0; background-color:#f7f3ed; color:#292524; font-family:Arial,Helvetica,sans-serif; -webkit-text-size-adjust:100%;">
<div style="display:none; max-height:0; overflow:hidden; opacity:0; color:transparent;">
    Confirmez votre adresse email pour sécuriser votre compte IvoirQuizz.
</div>

<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="width:100%; background-color:#f7f3ed;">
    <tr>
        <td align="center" style="padding:34px 14px;">
            <table role="presentation" width="600" cellspacing="0" cellpadding="0" border="0" class="email-shell" style="width:600px; max-width:600px; border-collapse:separate;">
                <tr>
                    <td style="height:6px; background-color:#f77f00; font-size:0; line-height:0;">&nbsp;</td>
                    <td style="height:6px; background-color:#ffffff; font-size:0; line-height:0;">&nbsp;</td>
                    <td style="height:6px; background-color:#009e60; font-size:0; line-height:0;">&nbsp;</td>
                </tr>
                <tr>
                    <td colspan="3" align="center" class="email-header" style="padding:34px 40px 30px; background-color:#fff8ef; border-right:1px solid #eadfd1; border-left:1px solid #eadfd1;">
                        <a href="{{ $homeUrl }}" style="text-decoration:none; color:#1c1917;" aria-label="IvoirQuizz">
                            <img src="{{ $logoUrl }}" width="92" height="92" alt="Logo IvoirQuizz" style="display:block; width:92px; height:92px; margin:0 auto 14px; border:0; border-radius:24px; object-fit:cover;">
                            <span style="display:block; font-size:24px; line-height:30px; font-weight:800; letter-spacing:-0.5px; color:#1c1917;">IvoirQuizz</span>
                            <span style="display:block; margin-top:5px; font-size:13px; line-height:20px; color:#78716c;">Le quiz qui fait voyager en Côte d’Ivoire</span>
                        </a>
                    </td>
                </tr>
                <tr>
                    <td colspan="3" class="email-card" style="padding:40px 48px 38px; background-color:#ffffff; border:1px solid #eadfd1; border-top:0; border-radius:0 0 18px 18px; box-shadow:0 10px 28px rgba(68,49,31,0.08);">
                        <p style="margin:0 0 9px; font-size:13px; line-height:20px; font-weight:700; letter-spacing:1.2px; text-transform:uppercase; color:#c45f00;">Bienvenue dans l’aventure</p>
                        <h1 class="email-title" style="margin:0 0 18px; font-size:32px; line-height:39px; letter-spacing:-0.8px; color:#1c1917;">Votre compte est presque prêt !</h1>
                        <p style="margin:0 0 28px; font-size:17px; line-height:28px; color:#57534e;">
                            Confirmez simplement votre adresse email pour sécuriser votre compte et profiter pleinement d’IvoirQuizz.
                        </p>

                        <table role="presentation" cellspacing="0" cellpadding="0" border="0" style="margin:0 0 30px;">
                            <tr>
                                <td style="border-radius:10px; background-color:#087a4d; box-shadow:0 4px 0 #055d3b;">
                                    <a href="{{ $verificationUrl }}" class="email-button" style="display:inline-block; padding:15px 25px; border:1px solid #087a4d; border-radius:10px; color:#ffffff; font-size:16px; line-height:20px; font-weight:700; text-decoration:none;">Vérifier mon adresse&nbsp; →</a>
                                </td>
                            </tr>
                        </table>

                        <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="width:100%; margin:0 0 26px; background-color:#fff8ef; border-radius:12px;">
                            <tr>
                                <td width="44" valign="top" style="width:44px; padding:17px 0 17px 17px; font-size:20px; line-height:24px;">🔒</td>
                                <td style="padding:16px 17px 16px 8px; font-size:14px; line-height:22px; color:#57534e;">
                                    Ce lien personnel expirera dans <strong style="color:#292524;">{{ $expiresInMinutes }} minutes</strong>. Ne le partagez avec personne.
                                </td>
                            </tr>
                        </table>

                        <p style="margin:0 0 10px; font-size:13px; line-height:21px; color:#78716c;">
                            Le bouton ne fonctionne pas ? Copiez ce lien dans votre navigateur :
                        </p>
                        <p style="margin:0; font-size:12px; line-height:19px; word-break:break-all;">
                            <a href="{{ $verificationUrl }}" style="color:#087a4d; text-decoration:underline;">{{ $verificationUrl }}</a>
                        </p>

                        <div style="height:1px; margin:30px 0 24px; background-color:#eee7df; font-size:0; line-height:0;">&nbsp;</div>
                        <p style="margin:0; font-size:13px; line-height:21px; color:#78716c;">
                            Vous n’avez pas créé de compte IvoirQuizz ? Ignorez simplement cet email : aucune action ne sera effectuée.
                        </p>
                    </td>
                </tr>
                <tr>
                    <td colspan="3" align="center" style="padding:24px 20px 0;">
                        <p style="margin:0 0 6px; font-size:12px; line-height:18px; color:#78716c;">Envoyé avec fierté depuis la Côte d’Ivoire 🇨🇮</p>
                        <p style="margin:0; font-size:11px; line-height:17px; color:#a8a29e;">© {{ now()->year }} IvoirQuizz · Email automatique, merci de ne pas répondre.</p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>
</body>
</html>
