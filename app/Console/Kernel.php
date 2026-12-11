<?php

namespace App\Console;

use App\Console\Commands\CountingDailyBalance;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
  /**
   * Define the application's command schedule.
   *
   * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
   * @return void
   */


  protected $commands = [
    CountingDailyBalance::class
  ];

  protected function schedule(Schedule $schedule)
  {
    // $schedule->command('inspire')->hourly();
    $schedule->command('app:counting-daily-balance')->everySecond();

    // Baris harian tidak lagi dijadwalkan (VPS tanpa cron, mas 2026-11-30): dibangkitkan
    // dari Kalender Kerja (tombol Bangkitkan), oleh baris pertama sebulan
    // (TransactionDailyClosing::booted), dan kantor baru oleh app_laravel saat dibuat.

    // Target minggu depan (auto) untuk kantor migrasi, H+1 dini hari. Hari tagih
    // yang sudah lewat tapi belum dicek KM tetap melahirkan target minggu depan
    // (source='auto', status belum dicek) supaya rantai tak putus saat kantor
    // membelot. KM tetap wajib cek; nilai auto ditimpa manual saat dicek.
    $schedule->command('target:auto')
      ->dailyAt('02:00')
      ->timezone('Asia/Jakarta')
      ->withoutOverlapping();
  }

  /**
   * Register the commands for the application.
   *
   * @return void
   */
  protected function commands()
  {
    $this->load(__DIR__ . '/Commands');

    require base_path('routes/console.php');
  }
}
