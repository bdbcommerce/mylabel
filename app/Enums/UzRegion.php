<?php

namespace App\Enums;

/**
 * The 14 top-level regions of Uzbekistan (12 viloyat, the Republic of Karakalpakstan and Tashkent city), for a
 * website request's delivery address (S4).
 */
enum UzRegion: string
{
    case TashkentCity = 'tashkent_city';
    case Tashkent = 'tashkent';
    case Andijan = 'andijan';
    case Bukhara = 'bukhara';
    case Fergana = 'fergana';
    case Jizzakh = 'jizzakh';
    case Kashkadarya = 'kashkadarya';
    case Khorezm = 'khorezm';
    case Namangan = 'namangan';
    case Navoiy = 'navoiy';
    case Samarkand = 'samarkand';
    case Surkhandarya = 'surkhandarya';
    case Syrdarya = 'syrdarya';
    case Karakalpakstan = 'karakalpakstan';

    public function label(?string $locale = null): string
    {
        return __("website.regions.{$this->value}", [], $locale);
    }
}
