<?php

namespace App\Enums;

/**
 * Un mòdul oficial del currículum, un mòdul lliure que en combina diversos, o un mòdul d'aula: els
 * equips d'una aula fan d'«alumnes» (només al curs Biblioteca, sense checks automàtics ni leaderboard).
 */
enum ModuleKind: string
{
    case Official = 'oficial';
    case Free = 'lliure';
    case Classroom = 'aula';
}
