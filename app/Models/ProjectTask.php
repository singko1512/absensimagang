<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ProjectTask extends Model
{
    use HasFactory;

    public const MODULE_ASSIGNMENT_PREFIX = 'Pengerjaan Modul: ';

    protected $table = 'md_project_tasks';

    protected $fillable = [
        'project_id',
        'module_id',
        'user_id',
        'judul',
        'deskripsi',
        'tanggal_mulai',
        'tanggal_selesai',
        'join_window_minutes',
        'join_dibuka_pada',
        'join_ditutup_pada',
        'status',
        'catatan_revisi',
        'file_lampiran',
        'laporan_kerja',
        'tanggal_selesai_kerja',
        'urutan',
    ];

    protected $casts = [
        'tanggal_mulai' => 'date',
        'tanggal_selesai' => 'date',
        'join_dibuka_pada' => 'datetime',
        'join_ditutup_pada' => 'datetime',
        'tanggal_selesai_kerja' => 'datetime',
    ];

    public function project()
    {
        return $this->belongsTo(Project::class, 'project_id');
    }

    public function module()
    {
        return $this->belongsTo(ProjectModule::class, 'module_id');
    }

    public function participants()
    {
        return $this->hasMany(ProjectTaskParticipant::class, 'task_id');
    }

    public function submissions()
    {
        return $this->hasMany(WorkSubmission::class, 'task_id');
    }

    public function replies()
    {
        return $this->hasMany(ProjectNoteReply::class, 'task_id');
    }

    public function getIsJoinOpenAttribute(): bool
    {
        if ($this->status !== 'open') {
            return false;
        }

        if (! $this->join_dibuka_pada) {
            return true;
        }

        return now(config('app.timezone'))->lessThanOrEqualTo($this->joinDeadline());
    }

    public function joinDeadline(): CarbonInterface
    {
        return $this->join_ditutup_pada
            ?: $this->join_dibuka_pada->copy()->addMinutes($this->join_window_minutes ?: 5);
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function getProgressPercentageAttribute(): float
    {
        return $this->status === 'selesai' ? 100.0 : 0.0;
    }

    public function recalculateModuleProgress(): void
    {
        if ($this->module) {
            $this->module->recalculateProgress();
        }
    }

    public function isModuleAssignment(): bool
    {
        return str_starts_with((string) $this->judul, self::MODULE_ASSIGNMENT_PREFIX);
    }

    /**
     * Auto-cancel tasks stuck in 'review' status from a previous day.
     * Called at the start of both AttendanceController@index and AdminController@dashboard.
     */
    public static function cleanupExpiredReviews(): void
    {
        $today = \Carbon\Carbon::today(config('app.timezone'));

        $expiredTasks = self::where('status', 'review')
            ->whereNotNull('tanggal_selesai_kerja')
            ->where('tanggal_selesai_kerja', '<', $today->toDateTimeString())
            ->get();

        foreach ($expiredTasks as $task) {
            \Illuminate\Support\Facades\DB::transaction(function () use ($task) {
                $userId    = $task->user_id;
                $isModuleTask = $task->isModuleAssignment();
                $moduleId  = $task->module_id;

                // Remove dependent records first
                \Illuminate\Support\Facades\DB::table('md_project_note_replies')->where('task_id', $task->id)->delete();
                \Illuminate\Support\Facades\DB::table('md_work_submissions')->where('task_id', $task->id)->delete();
                \Illuminate\Support\Facades\DB::table('md_project_task_participants')->where('task_id', $task->id)->delete();

                if ($isModuleTask) {
                    $task->delete();
                    if ($moduleId) {
                        $module = \App\Models\ProjectModule::find($moduleId);
                        $module?->recalculateProgress();
                    }
                } else {
                    $task->update([
                        'user_id'             => null,
                        'status'              => 'belum_dikerjakan',
                        'catatan_revisi'      => null,
                        'laporan_kerja'       => null,
                        'file_lampiran'       => null,
                        'tanggal_selesai_kerja' => null,
                    ]);
                    $task->recalculateModuleProgress();
                }

                \App\Models\ActivityLog::create([
                    'user_id'    => $userId,
                    'project_id' => $task->project_id,
                    'aktivitas'  => 'Sistem membatalkan tugas "' . $task->judul . '" karena tidak diverifikasi admin pada hari penyerahan.',
                ]);
            });
        }
    }
}
