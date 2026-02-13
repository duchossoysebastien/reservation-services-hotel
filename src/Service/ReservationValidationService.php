<?php

namespace App\Service;

use App\Entity\Reservation;
use App\Entity\Service;
use App\Repository\ReservationRepository;

/**
 * Service centralisé pour toutes les règles métier de validation des réservations
 */
class ReservationValidationService
{
    // Constantes pour les règles métier
    private const MAX_DURATION_HOURS = 4;
    private const OPENING_HOUR = 8;
    private const CLOSING_HOUR = 19;
    private const SLOT_INTERVAL_MINUTES = 30;
    
    // Jours de la semaine où les services sont disponibles (1 = lundi, 6 = samedi)
    private const AVAILABLE_DAYS = [1, 2, 3, 4, 5, 6];

    public function __construct(
        private ReservationRepository $reservationRepository
    ) {}

    /**
     * Valide une réservation selon toutes les règles métier
     * 
     * @return array Tableau d'erreurs (vide si validation OK)
     */
    public function validate(Reservation $reservation, ?Reservation $existingReservation = null): array
    {
        $errors = [];

        // Règle 1 : endAt doit être strictement supérieur à startAt
        if (!$this->validateEndAfterStart($reservation)) {
            $errors[] = 'La date de fin doit être strictement supérieure à la date de début.';
        }

        // Règle 2 : Durée maximale de 4 heures
        if (!$this->validateMaxDuration($reservation)) {
            $errors[] = 'La durée maximale d\'une réservation est de ' . self::MAX_DURATION_HOURS . ' heures.';
        }

        // Règle 3 : Pas de réservation dans le passé
        if (!$this->validateNotInPast($reservation)) {
            $errors[] = 'Impossible de réserver un créneau dans le passé.';
        }

        // Règle 4 : Créneaux dans les horaires d'ouverture
        if (!$this->validateOpeningHours($reservation)) {
            $errors[] = sprintf(
                'Les réservations sont possibles uniquement entre %dh00 et %dh00.',
                self::OPENING_HOUR,
                self::CLOSING_HOUR
            );
        }

        // Règle 5 : Créneaux par tranches de 30 minutes
        if (!$this->validateTimeSlots($reservation)) {
            $errors[] = 'Les créneaux doivent être par tranches de 30 minutes (ex: 08:00, 08:30, 09:00...).';
        }

        // Règle 6 : Disponible uniquement lundi-samedi
        if (!$this->validateAvailableDays($reservation)) {
            $errors[] = 'Les réservations sont possibles du lundi au samedi uniquement.';
        }

        // Règle 7 : Aucun chevauchement avec d'autres réservations
        if (!$this->validateNoOverlap($reservation, $existingReservation)) {
            $errors[] = 'Ce créneau est déjà réservé. Veuillez choisir un autre horaire.';
        }

        return $errors;
    }

    /**
     * Vérifie que endAt > startAt
     */
    private function validateEndAfterStart(Reservation $reservation): bool
    {
        return $reservation->getEndAt() > $reservation->getStartAt();
    }

    /**
     * Vérifie que la durée ne dépasse pas 4 heures
     */
    private function validateMaxDuration(Reservation $reservation): bool
    {
        $durationInMinutes = $reservation->getDurationInMinutes();
        return $durationInMinutes <= (self::MAX_DURATION_HOURS * 60);
    }

    /**
     * Vérifie que startAt est dans le futur
     */
    private function validateNotInPast(Reservation $reservation): bool
    {
        $now = new \DateTimeImmutable();
        return $reservation->getStartAt() > $now;
    }

    /**
     * Vérifie que les créneaux sont dans les horaires d'ouverture (08h-19h)
     */
    private function validateOpeningHours(Reservation $reservation): bool
    {
        $startHour = (int) $reservation->getStartAt()->format('H');
        $startMinute = (int) $reservation->getStartAt()->format('i');
        
        $endHour = (int) $reservation->getEndAt()->format('H');
        $endMinute = (int) $reservation->getEndAt()->format('i');

        // Vérifier l'heure de début
        if ($startHour < self::OPENING_HOUR) {
            return false;
        }

        // Vérifier l'heure de fin (ne doit pas dépasser 19h00)
        if ($endHour > self::CLOSING_HOUR) {
            return false;
        }

        // Si l'heure de fin est exactement 19h, les minutes doivent être 00
        if ($endHour === self::CLOSING_HOUR && $endMinute > 0) {
            return false;
        }

        return true;
    }

    /**
     * Vérifie que les créneaux sont par tranches de 30 minutes
     */
    private function validateTimeSlots(Reservation $reservation): bool
    {
        $startMinute = (int) $reservation->getStartAt()->format('i');
        $endMinute = (int) $reservation->getEndAt()->format('i');

        // Les minutes doivent être 00 ou 30
        $validMinutes = [0, 30];

        return in_array($startMinute, $validMinutes, true) 
            && in_array($endMinute, $validMinutes, true);
    }

    /**
     * Vérifie que la réservation est du lundi au samedi
     */
    private function validateAvailableDays(Reservation $reservation): bool
    {
        $dayOfWeek = (int) $reservation->getStartAt()->format('N'); // 1 = lundi, 7 = dimanche
        return in_array($dayOfWeek, self::AVAILABLE_DAYS, true);
    }

    /**
     * Vérifie qu'il n'y a pas de chevauchement avec d'autres réservations
     */
    private function validateNoOverlap(Reservation $reservation, ?Reservation $existingReservation = null): bool
    {
        $overlappingReservations = $this->reservationRepository->findOverlapping(
            $reservation->getService(),
            $reservation->getStartAt(),
            $reservation->getEndAt(),
            $existingReservation?->getId()
        );

        return count($overlappingReservations) === 0;
    }

    /**
     * Génère tous les créneaux disponibles pour un jour donné
     * 
     * @return array Tableau de créneaux [['start' => \DateTimeImmutable, 'end' => \DateTimeImmutable]]
     */
    public function generateAvailableSlots(\DateTimeImmutable $date, Service $service): array
    {
        $slots = [];
        
        // Créer un datetime pour le jour donné à l'heure d'ouverture
        $current = new \DateTimeImmutable(
            $date->format('Y-m-d') . ' ' . self::OPENING_HOUR . ':00:00'
        );
        
        $closingTime = new \DateTimeImmutable(
            $date->format('Y-m-d') . ' ' . self::CLOSING_HOUR . ':00:00'
        );

        // Générer les créneaux de 30 minutes
        while ($current < $closingTime) {
            $nextSlot = $current->modify('+' . self::SLOT_INTERVAL_MINUTES . ' minutes');
            
            if ($nextSlot <= $closingTime) {
                $slots[] = [
                    'start' => $current,
                    'end' => $nextSlot
                ];
            }
            
            $current = $nextSlot;
        }

        return $slots;
    }

    /**
     * Vérifie si un créneau spécifique est disponible
     */
    public function isSlotAvailable(
        Service $service, 
        \DateTimeImmutable $start, 
        \DateTimeImmutable $end,
        ?int $excludeReservationId = null
    ): bool {
        // Créer une réservation temporaire pour la validation
        $tempReservation = new Reservation();
        $tempReservation->setService($service);
        $tempReservation->setStartAt($start);
        $tempReservation->setEndAt($end);

        // Récupérer la réservation existante si on en exclut une
        $existingReservation = null;
        if ($excludeReservationId !== null) {
            $existingReservation = $this->reservationRepository->find($excludeReservationId);
        }

        $errors = $this->validate($tempReservation, $existingReservation);
        
        return count($errors) === 0;
    }

    /**
     * Retourne les constantes de configuration
     */
    public function getOpeningHour(): int
    {
        return self::OPENING_HOUR;
    }

    public function getClosingHour(): int
    {
        return self::CLOSING_HOUR;
    }

    public function getSlotIntervalMinutes(): int
    {
        return self::SLOT_INTERVAL_MINUTES;
    }

    public function getMaxDurationHours(): int
    {
        return self::MAX_DURATION_HOURS;
    }

    public function getAvailableDays(): array
    {
        return self::AVAILABLE_DAYS;
    }
}