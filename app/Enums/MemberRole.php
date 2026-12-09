<?php

namespace App\Enums;

/**
 * Rol d'una persona dins d'un curs (columna alumnes.rol). L'admin de tota la instal·lació és una
 * altra cosa: usuaris.es_admin.
 */
enum MemberRole: string
{
    case Student = 'alumne';
    case Teacher = 'professor';
    case CourseAdmin = 'admin';

    public function label(): string
    {
        return match ($this) {
            self::Student => 'Alumne',
            self::Teacher => 'Professor',
            self::CourseAdmin => 'Admin del curs',
        };
    }

    /** Professor o admin del curs: pot entrar al panell de gestió. */
    public function teaches(): bool
    {
        return $this !== self::Student;
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $r) => [$r->value => $r->label()])->all();
    }
}
