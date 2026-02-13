<?php

namespace App\Service;

use App\Entity\Service;
use App\Repository\ReservationRepository;

/**
 * Service pour générer et gérer l'affichage du calendrier
 */
class CalendarService
{
    public function __construct(
        private ReservationRepository $reservationRepository,
        private ReservationValidationService $validationService
    ) {}

    /**
     * Génère les données du calendrier pour un jour donné
     * 
     * @return array
     */
    public function generateDayCalendar(Service $service, \DateTimeImmutable $date): array
    {
        // Normaliser la date (début de journée)
        $normalizedDate = new \DateTimeImmutable($date->format('Y-m-d') . ' 00:00:00');
        
        // Générer tous les créneaux possibles
        $allSlots = $this->validationService->generateAvailableSlots($normalizedDate, $service);
        
        // Récupérer les réservations du jour
        $reservations = $this->reservationRepository->findByServiceAndDate(
            $service,
            $normalizedDate
        );
        
        // Marquer les créneaux comme disponibles ou réservés
        $calendar = [];
        
        foreach ($allSlots as $slot) {
            $isReserved = false;
            $reservation = null;
            
            foreach ($reservations as $res) {
                // Vérifier si ce créneau chevauche une réservation existante
                if ($this->slotsOverlap($slot['start'], $slot['end'], $res->getStartAt(), $res->getEndAt())) {
                    $isReserved = true;
                    $reservation = $res;
                    break;
                }
            }
            
            // Vérifier si le créneau est dans le passé
            $now = new \DateTimeImmutable();
            $isPast = $slot['start'] < $now;
            
            $calendar[] = [
                'start' => $slot['start'],
                'end' => $slot['end'],
                'startTime' => $slot['start']->format('H:i'),
                'endTime' => $slot['end']->format('H:i'),
                'isReserved' => $isReserved,
                'isPast' => $isPast,
                'isAvailable' => !$isReserved && !$isPast,
                'reservation' => $reservation
            ];
        }
        
        return $calendar;
    }

    /**
     * Génère une vue hebdomadaire du calendrier
     */
    public function generateWeekCalendar(Service $service, \DateTimeImmutable $date): array
    {
        // Obtenir le lundi de la semaine
        $dayOfWeek = (int) $date->format('N'); // 1 = lundi, 7 = dimanche
        $monday = $date->modify('-' . ($dayOfWeek - 1) . ' days');
        
        $weekData = [];
        
        // Générer les données pour chaque jour (lundi à samedi)
        for ($i = 0; $i < 6; $i++) {
            $currentDay = $monday->modify('+' . $i . ' days');
            
            $weekData[] = [
                'date' => $currentDay,
                'dayName' => $this->getDayName($currentDay),
                'dayNumber' => $currentDay->format('d'),
                'slots' => $this->generateDayCalendar($service, $currentDay),
                'isToday' => $currentDay->format('Y-m-d') === (new \DateTimeImmutable())->format('Y-m-d')
            ];
        }
        
        return $weekData;
    }

    /**
     * Vérifie si deux créneaux se chevauchent
     */
    private function slotsOverlap(
        \DateTimeImmutable $start1,
        \DateTimeImmutable $end1,
        \DateTimeImmutable $start2,
        \DateTimeImmutable $end2
    ): bool {
        // Deux créneaux se chevauchent si :
        // - Le début du créneau 1 est avant la fin du créneau 2 ET
        // - La fin du créneau 1 est après le début du créneau 2
        return $start1 < $end2 && $end1 > $start2;
    }

    /**
     * Retourne le nom du jour en français
     */
    private function getDayName(\DateTimeImmutable $date): string
    {
        $days = [
            1 => 'Lundi',
            2 => 'Mardi',
            3 => 'Mercredi',
            4 => 'Jeudi',
            5 => 'Vendredi',
            6 => 'Samedi',
            7 => 'Dimanche'
        ];
        
        return $days[(int) $date->format('N')];
    }

    /**
     * Génère les liens de navigation (jour précédent/suivant)
     */
    public function getNavigationDates(\DateTimeImmutable $currentDate): array
    {
        return [
            'previous' => $currentDate->modify('-1 day'),
            'next' => $currentDate->modify('+1 day'),
            'today' => new \DateTimeImmutable()
        ];
    }

    /**
     * Génère les liens de navigation hebdomadaire
     */
    public function getWeekNavigationDates(\DateTimeImmutable $currentDate): array
    {
        return [
            'previous' => $currentDate->modify('-1 week'),
            'next' => $currentDate->modify('+1 week'),
            'today' => new \DateTimeImmutable()
        ];
    }

    /**
     * Récupère les statistiques du calendrier pour un service et une date
     */
    public function getCalendarStats(Service $service, \DateTimeImmutable $date): array
    {
        $slots = $this->generateDayCalendar($service, $date);
        
        $total = count($slots);
        $reserved = count(array_filter($slots, fn($slot) => $slot['isReserved']));
        $available = count(array_filter($slots, fn($slot) => $slot['isAvailable']));
        $past = count(array_filter($slots, fn($slot) => $slot['isPast']));
        
        return [
            'total' => $total,
            'reserved' => $reserved,
            'available' => $available,
            'past' => $past,
            'occupancyRate' => $total > 0 ? round(($reserved / $total) * 100, 1) : 0
        ];
    }

    /**
     * Trouve les prochains créneaux disponibles
     */
    public function getNextAvailableSlots(Service $service, int $count = 5): array
    {
        $availableSlots = [];
        $currentDate = new \DateTimeImmutable();
        $maxDays = 30; // Chercher sur 30 jours maximum
        $daysChecked = 0;
        
        while (count($availableSlots) < $count && $daysChecked < $maxDays) {
            $slots = $this->generateDayCalendar($service, $currentDate);
            
            foreach ($slots as $slot) {
                if ($slot['isAvailable'] && count($availableSlots) < $count) {
                    $availableSlots[] = $slot;
                }
            }
            
            $currentDate = $currentDate->modify('+1 day');
            $daysChecked++;
        }
        
        return $availableSlots;
    }

    /**
     * Vérifie si une date donnée est un jour ouvrable (lundi-samedi)
     */
    public function isWorkingDay(\DateTimeImmutable $date): bool
    {
        $dayOfWeek = (int) $date->format('N');
        return in_array($dayOfWeek, $this->validationService->getAvailableDays(), true);
    }

    /**
     * Obtient la prochaine date ouvrable
     */
    public function getNextWorkingDay(\DateTimeImmutable $date): \DateTimeImmutable
    {
        $nextDay = $date->modify('+1 day');
        
        while (!$this->isWorkingDay($nextDay)) {
            $nextDay = $nextDay->modify('+1 day');
        }
        
        return $nextDay;
    }
}