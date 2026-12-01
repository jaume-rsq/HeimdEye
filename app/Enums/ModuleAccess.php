<?php

namespace App\Enums;

/**
 * Accés d'una persona a un mòdul (columna modul_alumne.acces). Propi: l'alumne hi està matriculat o
 * el professor l'imparteix. Lectura: un mòdul alien que només es pot veure.
 */
enum ModuleAccess: string
{
    case Own = 'propi';
    case Read = 'lectura';
}
