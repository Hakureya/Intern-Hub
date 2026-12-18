<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\HandlesWorkTaskFiles;
use App\Models\User;
use App\Models\WorkTask;
use App\Models\WorkTaskAssignee;
use App\Models\WorkTaskAttachment;
use App\Models\WorkTaskPartnerRequest;
use App\Models\WorkTaskReference;
use App\Support\TaskHistory;
use App\Support\WorkLogReport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Log pekerjaan sisi peserta magang. */
class UserWorkTaskController extends Controller
{
    use HandlesWorkTaskFiles;

    private const PROOF_MIMES = 'jpg,jpeg,png,webp,gif,pdf,doc,docx,xls,xlsx,ppt,pptx,zip';

    public function __construct()
    {
        $this->middleware('auth');
        $this->middleware(function ($request, $next) {
            abort_unless(auth()->user() && auth()->user()->hasRole('user'), 403);

            return $next($request);
        });
    }

    public function index(Request $request)
    {
        $me = auth()->user();
        $month = $this->monthParam($request);
        $status = (string) $request->input('status', '');
        $status = in_array($status, ['belum', 'menunggu', 'sudah'], true) ? $status : '';
        $search = trim((string) $request->input('q', ''));
        $type = WorkTask::typeParam($request->input('type'));
        $kind = WorkTask::kindFilterParam($request->input('kind'));

        $tasks = WorkTask::with(['assignees.user.division', 'assignees.user.mentor', 'creator'])
            ->withSum('progress as progress_sum_quantity', 'quantity')
            ->visibleTo($me)
            ->inMonth($month)
            ->where('work_tasks.type', $type)
            ->when($type === WorkTask::TYPE_DAILY, function ($q) use ($kind) {
                $q->ofKind($kind); // tab: dicatat setelah selesai / dicatat bertahap
            })
            ->when($search !== '', function ($q) use ($search) {
                $q->search($search);
            })
            ->orderByRaw('COALESCE(work_tasks.start_date, work_tasks.worked_on, DATE(work_tasks.created_at)) desc')
            ->orderByDesc('work_tasks.id')
            ->get();

        $rows = $tasks->map(function ($task) use ($me) {
            return [
                'task' => $task,
                'mine' => $task->assignees->firstWhere('user_id', $me->id),
                'people' => $task->assignees->where('user_id', '!=', $me->id)->map(function ($a) use ($me) {
                    return WorkTask::cardPayload($a->user, $me);
                })->values()->all(),
            ];
        });

        $typeCounts = [
            WorkTask::TYPE_PROJECT => WorkTask::visibleTo($me)->inMonth($month)->where('work_tasks.type', WorkTask::TYPE_PROJECT)->count(),
            WorkTask::TYPE_DAILY => WorkTask::visibleTo($me)->inMonth($month)->where('work_tasks.type', WorkTask::TYPE_DAILY)->count(),
        ];

        $kindCounts = [
            WorkTask::KIND_ALL => WorkTask::visibleTo($me)->inMonth($month)->where('work_tasks.type', WorkTask::TYPE_DAILY)->count(),
            WorkTask::KIND_RECORD => WorkTask::visibleTo($me)->inMonth($month)->where('work_tasks.type', WorkTask::TYPE_DAILY)->ofKind(WorkTask::KIND_RECORD)->count(),
            WorkTask::KIND_CHILDREN => WorkTask::visibleTo($me)->inMonth($month)->where('work_tasks.type', WorkTask::TYPE_DAILY)->ofKind(WorkTask::KIND_CHILDREN)->count(),
        ];

        $stats = [
            'belum' => $rows->filter(function ($r) { return optional($r['mine'])->status === 'belum'; })->count(),
            'menunggu' => $rows->filter(function ($r) { return optional($r['mine'])->status === 'menunggu'; })->count(),
            'sudah' => $rows->filter(function ($r) { return optional($r['mine'])->status === 'sudah'; })->count(),
        ];

        if ($status !== '') {
            $rows = $rows->filter(function ($r) use ($status) {
                return optional($r['mine'])->status === $status;
            })->values();
        }

        // Kartu dikelompokkan per tanggal mulai (sama seperti halaman mentor), terbaru di atas.
        $groups = $rows->groupBy(function ($r) {
            return $r['task']->workedDate()->toDateString();
        });

        // Diterima / Dikirim hanya memuat permintaan yang masih menunggu; yang sudah diproses pindah ke Riwayat.
        $received = WorkTaskPartnerRequest::with(['task', 'from.division'])
            ->where('to_user_id', $me->id)
            ->where('status', WorkTaskPartnerRequest::PENDING)->latest()->get();
        $sent = WorkTaskPartnerRequest::with(['task', 'to.division'])
            ->where('from_user_id', $me->id)
            ->where('status', WorkTaskPartnerRequest::PENDING)->latest()->get();
        $history = WorkTaskPartnerRequest::with(['task', 'from.division', 'to.division'])
            ->where(function ($q) use ($me) {
                $q->where('to_user_id', $me->id)->orWhere('from_user_id', $me->id);
            })
            ->where('status', '!=', WorkTaskPartnerRequest::PENDING)
            ->orderByDesc('updated_at')->orderByDesc('id')->get();

        return view('user.work-logs.index', [
            'rows' => $rows,
            'groups' => $groups,
            'month' => $month,
            'search' => $search,
            'status' => $status,
            'type' => $type,
            'kind' => $kind,
            'kindCounts' => $kindCounts,
            'typeCounts' => $typeCounts,
            'stats' => $stats,
            'received' => $received,
            'sent' => $sent,
            'history' => $history,
            'exportCategories' => $this->exportCategories($me),
            'pendingCount' => $received->count(),
        ]);
    }

    /** Pilihan kategori untuk export: hanya kategori tugas harian yang pernah dikerjakan (sudah selesai) oleh peserta. */
    private function exportCategories(User $me): array
    {
        return WorkLogReport::usedCategories($me);
    }

    /** Teks periode magang peserta, mis. "01/09/2026 – 30/11/2026"; null bila belum diisi. */
    private function internshipPeriod(User $me): ?string
    {
        if (! $me->internship_start_date && ! $me->internship_end_date) {
            return null;
        }
        $fmt = function ($d) {
            return $d ? \Carbon\Carbon::parse($d)->format('d/m/Y') : '?';
        };

        return $fmt($me->internship_start_date) . ' – ' . $fmt($me->internship_end_date);
    }

    /**
     * Export hasil pekerjaan ke dokumen Word.
     * Hanya pekerjaan berstatus sudah selesai; memuat seluruh data; periode hanya format pengelompokan tanggal pada dokumen.
     */
    public function export(Request $request)
    {
        $me = auth()->user();

        $data = $request->validate([
            'type' => 'required|in:project,daily,both',
            'period' => 'required|in:day,week,month',
            'categories' => 'required_unless:type,project|nullable|array',
            'categories.*' => 'string|max:100',
        ], [
            'type.required' => 'Pilih jenis tugas yang ingin diexport.',
            'period.required' => 'Pilih periode export.',
            'categories.required' => 'Pilih minimal satu kategori.',
        ]);

        $types = $data['type'] === 'both' ? [WorkTask::TYPE_PROJECT, WorkTask::TYPE_DAILY] : [$data['type']];
        $categories = array_values(array_unique($data['categories'] ?? []));

        $items = WorkLogReport::collect($me, $types, $categories);

        if (! $items) {
            return back()->withInput()->withErrors([
                'export' => 'Tidak ada pekerjaan berstatus selesai pada jenis tugas dan kategori yang dipilih.',
            ]);
        }

        $meta = [
            'name' => $me->name,
            'institution' => $me->institution,
            'division' => optional($me->division)->name,
            'mentor' => optional($me->mentor)->name,
            'kind' => WorkLogReport::PERIODS[$data['period']],
            'period' => $data['period'],
            'typeLabel' => WorkLogReport::TYPES[$data['type']],
            'types' => $types,
            'internship' => $this->internshipPeriod($me),
            'printedAt' => now()->locale('id')->translatedFormat('d F Y, H:i'),
        ];

        $tmp = tempnam(sys_get_temp_dir(), 'wlx');
        try {
            WorkLogReport::render($meta, $items, $tmp);
        } catch (\Throwable $e) {
            @unlink($tmp);
            report($e);

            return back()->withInput()->withErrors(['export' => 'Dokumen gagal dibuat. Pastikan ekstensi zip PHP aktif di server.']);
        }

        $filename = 'Log_Pekerjaan_' . Str::slug($me->name, '_') . '_' . $data['period'] . '.docx';

        return response()->download($tmp, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        ])->deleteFileAfterSend(true);
    }

    public function create(Request $request)
    {
        return view('user.work-logs.create', [
            'task' => null,
            'type' => WorkTask::typeParam($request->input('type')),
            'kind' => WorkTask::kindParam($request->input('kind')),
            'categories' => \App\Models\WorkCategory::namesFor(auth()->user()->division_id),
            'partners' => $this->partnerCandidates(auth()->user()),
        ]);
    }

    /**
     * Rentang tanggal tugas yang dicatat peserta:
     * tanggal mulai tidak boleh di masa depan dan tidak sebelum periode magang dimulai;
     * tanggal selesai tidak boleh sebelum tanggal mulai. Pada tugas proyek ($allowFutureEnd) tanggal selesai boleh setelah
     * hari ini dan otomatis menjadi tenggat; pada dicatat setelah selesai tanggal selesai tidak boleh melewati hari ini.
     */
    private function dateRules($user, bool $allowFutureEnd = false): array
    {
        $startRules = ['required', 'date', 'before_or_equal:today'];

        if ($user->internship_start_date) {
            $start = \Carbon\Carbon::parse($user->internship_start_date);
            if ($start->lte(now())) {
                $startRules[] = 'after_or_equal:' . $start->toDateString();
            }
        }

        $endRules = ['required', 'date', 'after_or_equal:start_date'];
        if (! $allowFutureEnd) {
            $endRules[] = 'before_or_equal:today';
        }

        return [
            'start_date' => $startRules,
            'end_date' => $endRules,
        ];
    }

    private function dateMessages(): array
    {
        return [
            'start_date.required' => 'Tanggal mulai wajib diisi.',
            'start_date.date' => 'Tanggal mulai tidak valid.',
            'start_date.before_or_equal' => 'Tanggal mulai tidak boleh melewati hari ini.',
            'start_date.after_or_equal' => 'Tanggal mulai tidak boleh sebelum periode magang dimulai.',
            'end_date.required' => 'Tanggal selesai wajib diisi.',
            'end_date.date' => 'Tanggal selesai tidak valid.',
            'end_date.after_or_equal' => 'Tanggal selesai tidak boleh sebelum tanggal mulai.',
            'end_date.before_or_equal' => 'Tanggal selesai tidak boleh melewati hari ini.',
        ];
    }

    /**
     * Aturan isian tugas harian.
     * Dengan progres harian: satuan wajib, target total opsional (tanggal & jumlah diisi per progres harian).
     * Pencatatan: tanggal mulai, tanggal selesai, Total selesai (+ status pengerjaan).
     */
    private function dailyRules($user, $keepCategory = null, bool $children = false, $minDeadline = null): array
    {
        $allowed = array_values(array_unique(array_filter(array_merge(\App\Models\WorkCategory::namesFor($user->division_id), [$keepCategory]))));

        $rules = [
            'category' => ['nullable', 'string', 'max:40', \Illuminate\Validation\Rule::in($allowed)],
            'quantity_unit' => $children ? 'required|string|max:40' : 'nullable|string|max:40|required_with:quantity',
        ];

        if ($children) {
            // Dicatat bertahap: tenggat opsional. Dicatat setelah selesai tidak punya tenggat.
            $rules['deadline'] = ['nullable', 'date', 'after_or_equal:' . ($minDeadline ?: 'today')];
            $rules['target_quantity'] = 'nullable|integer|min:1|max:1000000';
        } else {
            $rules += $this->dateRules($user);
            $rules['quantity'] = 'nullable|integer|min:0|max:1000000';
        }

        return $rules;
    }

    private function dailyMessages(): array
    {
        return array_merge($this->dateMessages(), [
            'category.in' => 'Kategori tidak valid.',
            'quantity.integer' => 'Total selesai harus berupa angka bulat.',
            'quantity.min' => 'Total selesai tidak boleh negatif.',
            'quantity_unit.required' => 'Jenis satuan wajib diisi untuk tugas yang dicatat bertahap.',
            'quantity_unit.required_with' => 'Jenis satuan wajib diisi bila jumlah diisi.',
            'target_quantity.min' => 'Target minimal 1.',
            'deadline.date' => 'Tenggat tidak valid.',
            'deadline.after_or_equal' => 'Tenggat tidak boleh sebelum tanggal mulai tugas.',
        ]);
    }

    private function storeDaily(Request $request)
    {
        $me = auth()->user();
        $children = $request->boolean('has_children');

        $data = $request->validate(array_merge([
            'title' => 'required|string|max:150',
            'description' => 'required|string|max:5000',
            'partners' => 'nullable|array',
            'partners.*' => 'integer',
            'link_urls' => 'nullable|array|max:10',
            'link_urls.*' => 'nullable|url|max:500',
            'link_labels' => 'nullable|array',
            'link_labels.*' => 'nullable|string|max:120',
        ], $this->dailyRules($me, null, $children), $this->attachFormRules()), array_merge($this->attachmentMessages(), $this->attachFormMessages(), $this->dailyMessages(), [
            'link_urls.max' => 'Maksimal 10 tautan.',
            'link_urls.*.url' => 'Tautan harus diawali http:// atau https://.',
        ]));

        // Kolaborasi hanya untuk tugas dengan progres harian; pencatatan tetap milik satu orang.
        $partnerIds = $children ? array_values(array_unique(array_map('intval', $data['partners'] ?? []))) : [];
        if (array_diff($partnerIds, $this->partnerCandidates($me)->pluck('id')->all())) {
            return back()->withInput()->withErrors(['partners' => 'Teman yang dipilih harus satu divisi dengan Anda.']);
        }

        $links = $this->pairLinks($data['link_urls'] ?? [], $data['link_labels'] ?? []);
        $refLinks = $this->pairLinks($data['reference_links'] ?? [], $data['reference_link_labels'] ?? []);

        // Pencatatan langsung diajukan: bukti wajib sudah dilampirkan bila dipilih wajib.
        if (! $children && $data['require_attachment'] === '1' && ! array_filter((array) $request->file('files', [])) && ! $links) {
            return back()->withInput()->withErrors(['files' => 'Bukti pengerjaan wajib dilampirkan (minimal satu file atau tautan).']);
        }
        $storedRefs = $this->storeReferenceFiles((array) $request->file('reference_files', []));

        $task = null;
        DB::transaction(function () use ($data, $me, $request, $links, $refLinks, $storedRefs, $children, $partnerIds, &$task) {
            $hasQty = ! $children && isset($data['quantity']) && $data['quantity'] !== null;
            $unit = trim((string) ($data['quantity_unit'] ?? ''));
            $start = $children ? now()->toDateString() : $data['start_date'];
            $deadline = $children ? ($data['deadline'] ?? null) : null; // pencatatan tidak punya tenggat

            $task = WorkTask::create([
                'type' => WorkTask::TYPE_DAILY,
                'code' => WorkTask::generateCode(WorkTask::TYPE_DAILY, WorkTask::divisionIdFor($me->id)),
                'title' => trim($data['title']),
                'description' => trim($data['description']),
                'category' => $data['category'] ?? null,
                'has_children' => $children,
                'target_quantity' => $children && ! empty($data['target_quantity']) ? (int) $data['target_quantity'] : null,
                'quantity' => $hasQty ? (int) $data['quantity'] : null,
                'quantity_unit' => $unit !== '' ? $unit : null,
                'work_status' => null,
                'deadline' => $deadline,
                'worked_on' => $start,
                'start_date' => $start,
                'end_date' => $children ? $deadline : $data['end_date'],
                'require_attachment' => $data['require_attachment'] === '1',
                'is_self' => true,
                'created_by' => $me->id,
            ]);
            $this->addReferences($task, $storedRefs, $refLinks);

            $assignee = WorkTaskAssignee::create([
                'work_task_id' => $task->id,
                'user_id' => $me->id,
                // Pencatatan langsung diajukan; tugas dengan progres harian diajukan setelah progres hariannya terisi.
                'status' => $children ? WorkTaskAssignee::BELUM : WorkTaskAssignee::MENUNGGU,
                'submitted_at' => $children ? null : now(),
            ]);

            $this->addAttachments($task, $assignee, (array) $request->file('files', []), null, null, $links);

            foreach ($partnerIds as $partnerId) {
                WorkTaskPartnerRequest::create([
                    'work_task_id' => $task->id,
                    'from_user_id' => $me->id,
                    'to_user_id' => $partnerId,
                    'status' => WorkTaskPartnerRequest::PENDING,
                ]);
            }
        });

        if ($children) {
            flash()->success('Berhasil', 'Tugas dibuat. Catat progres harian (tanggal pengerjaan + Total selesai) di bawah.'
                . ($partnerIds ? ' Permintaan dikirim ke teman.' : ''));

            return redirect()->route('user.work-logs.show', $task);
        }

        flash()->success('Berhasil', 'Tugas harian dicatat dan menunggu persetujuan mentor.');

        return redirect()->route('user.work-logs.index', ['type' => WorkTask::TYPE_DAILY]);
    }

    public function store(Request $request)
    {
        if ($request->input('type') === WorkTask::TYPE_DAILY) {
            return $this->storeDaily($request);
        }

        $me = auth()->user();

        $data = $request->validate(array_merge([
            'title' => 'required|string|max:150',
            'description' => 'required|string|max:5000',
            'partners' => 'nullable|array',
            'partners.*' => 'integer',
            'link_urls' => 'nullable|array|max:10',
            'link_urls.*' => 'nullable|url|max:500',
            'link_labels' => 'nullable|array',
            'link_labels.*' => 'nullable|string|max:120',
        ], $this->dateRules($me, true), $this->attachFormRules()), array_merge($this->attachmentMessages(), $this->attachFormMessages(), $this->dateMessages(), [
            'link_urls.max' => 'Maksimal 10 tautan.',
            'link_urls.*.url' => 'Tautan harus diawali http:// atau https://.',
        ]));

        // Lampiran bukti bersifat opsional pada tugas mandiri.
        // Tanggal selesai setelah hari ini menjadi tenggat: tugas masih berjalan, diajukan peserta nanti dari halaman detail.
        $deadline = WorkTask::deadlineFromEnd($data['end_date']);
        $refLinks = $this->pairLinks($data['reference_links'] ?? [], $data['reference_link_labels'] ?? []);

        $partnerIds = array_values(array_unique(array_map('intval', $data['partners'] ?? [])));
        $allowed = $this->partnerCandidates($me)->pluck('id')->all();

        if (array_diff($partnerIds, $allowed)) {
            return back()->withInput()->withErrors(['partners' => 'Teman yang dipilih harus satu divisi dengan Anda.']);
        }

        $links = $this->pairLinks($data['link_urls'] ?? [], $data['link_labels'] ?? []);

        // Tanpa tenggat = pekerjaan sudah selesai dan langsung diajukan: bukti wajib sudah dilampirkan bila dipilih wajib.
        if (! $deadline && $data['require_attachment'] === '1' && ! array_filter((array) $request->file('files', [])) && ! $links) {
            return back()->withInput()->withErrors(['files' => 'Bukti pengerjaan wajib dilampirkan (minimal satu file atau tautan).']);
        }
        $storedRefs = $this->storeReferenceFiles((array) $request->file('reference_files', []));

        DB::transaction(function () use ($data, $me, $request, $partnerIds, $links, $deadline, $refLinks, $storedRefs) {
            $task = WorkTask::create([
                'type' => WorkTask::TYPE_PROJECT,
                'code' => WorkTask::generateCode(WorkTask::TYPE_PROJECT, WorkTask::divisionIdFor($me->id)),
                'title' => trim($data['title']),
                'description' => trim($data['description']),
                'deadline' => $deadline,
                'worked_on' => $data['start_date'],
                'start_date' => $data['start_date'],
                'end_date' => $data['end_date'],
                'require_attachment' => $data['require_attachment'] === '1',
                'is_self' => true,
                'created_by' => $me->id,
            ]);
            $this->addReferences($task, $storedRefs, $refLinks);

            $assignee = WorkTaskAssignee::create([
                'work_task_id' => $task->id,
                'user_id' => $me->id,
                // Pekerjaan yang sudah selesai langsung diajukan; yang punya tenggat diajukan setelah selesai dikerjakan.
                'status' => $deadline ? WorkTaskAssignee::BELUM : WorkTaskAssignee::MENUNGGU,
                'submitted_at' => $deadline ? null : now(),
            ]);

            $this->addAttachments(
                $task,
                $assignee,
                (array) $request->file('files', []),
                null,
                null,
                $links
            );

            foreach ($partnerIds as $partnerId) {
                WorkTaskPartnerRequest::create([
                    'work_task_id' => $task->id,
                    'from_user_id' => $me->id,
                    'to_user_id' => $partnerId,
                    'status' => WorkTaskPartnerRequest::PENDING,
                ]);
            }
        });

        flash()->success('Berhasil', ($deadline
            ? 'Tugas dibuat dengan tenggat ' . \Carbon\Carbon::parse($deadline)->locale('id')->translatedFormat('d M Y') . '. Ajukan tandai selesai dari halaman detail setelah pekerjaan selesai.'
            : 'Tugas dicatat dan menunggu persetujuan mentor.')
            . ($partnerIds ? ' Permintaan dikirim ke teman.' : ''));

        return redirect()->route('user.work-logs.index');
    }

    public function show(WorkTask $task)
    {
        $me = auth()->user();
        abort_unless($task->isVisibleTo($me), 403);

        $task->load('creator', 'references.uploader', 'assignees.user.division', 'assignees.user.mentor', 'assignees.attachments.uploader');
        $mine = $task->assignees->firstWhere('user_id', $me->id);
        $canInvite = $task->canInviteBy($me);

        return view('user.work-logs.show', [
            'task' => $task,
            'mine' => $mine,
            'canWork' => $mine && $mine->status !== WorkTaskAssignee::SUDAH,
            'people' => $task->assignees->where('user_id', '!=', $me->id)->map(function ($a) use ($me) {
                return WorkTask::cardPayload($a->user, $me);
            })->values()->all(),
            'canEdit' => $task->canBeEditedBy($me),
            'canAddRef' => $task->canAddReferencesBy($me),
            'canCancel' => $task->canBeCancelledBy($me),
            'canInvite' => $canInvite,
            'inviteCandidates' => $canInvite ? $this->inviteCandidates($task, $me) : collect(),
            'invites' => $task->is_self
                ? $task->partnerRequests()->with('to')->whereIn('status', [WorkTaskPartnerRequest::PENDING, WorkTaskPartnerRequest::DECLINED])->orderBy('id')->get()
                : collect(),
        ]);
    }

    /** Undang teman satu divisi ke tugas yang sudah berjalan (alurnya sama dengan saat membuat tugas). */
    public function invite(Request $request, WorkTask $task)
    {
        $me = auth()->user();
        abort_unless($task->canInviteBy($me), 403);

        $data = $request->validate([
            'partners' => 'required|array|min:1',
            'partners.*' => 'integer',
        ], ['partners.required' => 'Pilih minimal satu teman.', 'partners.min' => 'Pilih minimal satu teman.']);

        $ids = array_values(array_unique(array_map('intval', $data['partners'])));
        $candidates = $this->inviteCandidates($task, $me);

        if (array_diff($ids, $candidates->pluck('id')->all())) {
            return back()->withErrors(['partners' => 'Teman yang dipilih tidak valid, beda divisi, atau sudah terlibat.']);
        }

        DB::transaction(function () use ($task, $me, $ids) {
            foreach ($ids as $id) {
                // Undangan yang pernah ditolak dibuka lagi (satu baris per tugas & teman).
                WorkTaskPartnerRequest::updateOrCreate(
                    ['work_task_id' => $task->id, 'to_user_id' => $id],
                    ['from_user_id' => $me->id, 'status' => WorkTaskPartnerRequest::PENDING, 'responded_at' => null]
                );
            }
        });

        TaskHistory::record($task, $me, [TaskHistory::note('Kolaborasi', 'Mengundang: ' . $candidates->whereIn('id', $ids)->pluck('name')->implode(', '))]);

        flash()->success('Berhasil', 'Undangan dikirim ke ' . count($ids) . ' teman.');

        return redirect()->route('user.work-logs.show', $task);
    }

    /** Pengirim membatalkan undangan yang masih menunggu. Undangan yang sudah diterima/ditolak tidak bisa dibatalkan. */
    public function cancelInvite(WorkTask $task, WorkTaskPartnerRequest $partnerRequest)
    {
        $me = auth()->user();

        abort_unless((int) $partnerRequest->work_task_id === (int) $task->id, 404);
        abort_unless((int) $partnerRequest->from_user_id === (int) $me->id, 403);

        if ($partnerRequest->status !== WorkTaskPartnerRequest::PENDING) {
            flash()->error('Gagal', 'Undangan ini sudah diproses, tidak bisa dibatalkan.');

            return redirect()->route('user.work-logs.show', $task);
        }

        $name = optional($partnerRequest->to)->name ?: '-';
        $partnerRequest->update(['status' => WorkTaskPartnerRequest::CANCELLED, 'responded_at' => now()]);

        TaskHistory::record($task, $me, [TaskHistory::note('Kolaborasi', 'Membatalkan undangan: ' . $name)]);

        flash()->success('Berhasil', 'Undangan ke ' . $name . ' dibatalkan.');

        return redirect()->route('user.work-logs.show', $task);
    }

    /** Teman satu divisi yang belum terlibat dan belum punya undangan menunggu pada tugas ini. */
    private function inviteCandidates(WorkTask $task, User $me)
    {
        $busy = $task->assignees()->pluck('user_id')
            ->merge($task->partnerRequests()->where('status', WorkTaskPartnerRequest::PENDING)->pluck('to_user_id'))
            ->all();

        return $this->partnerCandidates($me)->reject(function ($u) use ($busy) {
            return in_array($u->id, $busy, true);
        })->values();
    }

    public function edit(WorkTask $task)
    {
        $me = auth()->user();
        abort_unless($task->isVisibleTo($me), 403);

        if (! $task->canBeEditedBy($me)) {
            flash()->error('Tidak bisa diedit', 'Tugas hanya bisa diedit oleh pembuat atau rekan kolaborasinya, dan sebelum tenggat.');

            return redirect()->route('user.work-logs.show', $task);
        }

        return view('user.work-logs.create', [
            'task' => $task,
            'type' => $task->type,
            'categories' => array_values(array_unique(array_filter(array_merge(\App\Models\WorkCategory::namesFor($me->division_id), [$task->category])))),
            'partners' => collect(),
        ]);
    }

    public function update(Request $request, WorkTask $task)
    {
        $me = auth()->user();
        abort_unless($task->isVisibleTo($me), 403);

        if (! $task->canBeEditedBy($me)) {
            flash()->error('Tidak bisa diedit', 'Tugas hanya bisa diedit oleh pembuat atau rekan kolaborasinya, dan sebelum tenggat.');

            return redirect()->route('user.work-logs.show', $task);
        }

        $rules = [
            'title' => 'required|string|max:150',
            'description' => 'required|string|max:5000',
            'require_attachment' => 'nullable|in:0,1',
        ];
        $messages = $this->dateMessages();
        if ($task->isDaily()) {
            $rules += $this->dailyRules($me, $task->category, (bool) $task->has_children, $task->workedDate()->toDateString());
            $messages += $this->dailyMessages();
        } elseif ($task->is_self) {
            $rules += $this->dateRules($me, true); // tugas proyek: tanggal selesai boleh setelah hari ini (menjadi tenggat)
        }
        $data = $request->validate($rules, $messages);

        // Catatan perubahan untuk popup Riwayat (dihitung sebelum data diubah).
        $changes = [];
        if ((string) $task->title !== trim($data['title'])) {
            $changes[] = TaskHistory::change('Judul', $task->title, trim($data['title']));
        }
        if (trim((string) $task->description) !== trim($data['description'])) {
            $changes[] = TaskHistory::change('Deskripsi', $task->description, trim($data['description']));
        }
        $fmt = function ($d) { return \Carbon\Carbon::parse($d)->locale('id')->translatedFormat('d M Y'); };
        $dateUpdate = [];
        if ($task->isDaily()) {
            $children = (bool) $task->has_children;
            $unit = trim((string) ($data['quantity_unit'] ?? ''));
            $deadline = $children ? ($data['deadline'] ?? null) : null; // pencatatan tidak punya tenggat

            if ((string) $task->category !== (string) ($data['category'] ?? '')) {
                $changes[] = TaskHistory::change('Kategori', $task->categoryLabel() ?: '-', ($data['category'] ?? '-'));
            }
            if ((string) $task->quantity_unit !== $unit) {
                $changes[] = TaskHistory::change('Jenis satuan', $task->quantity_unit ?: '-', $unit !== '' ? $unit : '-');
            }
            if (optional($task->deadline)->toDateString() !== $deadline) {
                $changes[] = TaskHistory::change('Tenggat', $task->deadline ? $fmt($task->deadline) : '-', $deadline ? $fmt($deadline) : '-');
            }

            $dateUpdate = [
                'category' => $data['category'] ?? null,
                'quantity_unit' => $unit !== '' ? $unit : null,
                'deadline' => $deadline,
            ];

            if ($children) {
                $newTarget = ! empty($data['target_quantity']) ? (int) $data['target_quantity'] : null;
                if ($task->target_quantity !== $newTarget) {
                    $changes[] = TaskHistory::change('Target total', $task->target_quantity !== null ? (string) $task->target_quantity : '-', $newTarget !== null ? (string) $newTarget : '-');
                }
                $dateUpdate += ['target_quantity' => $newTarget, 'end_date' => $deadline];
            } else {
                $oldStart = $task->workedDate()->toDateString();
                $oldEnd = optional($task->endDate())->toDateString();
                $newStart = \Carbon\Carbon::parse($data['start_date'])->toDateString();
                $newEnd = \Carbon\Carbon::parse($data['end_date'])->toDateString();
                if ($oldStart !== $newStart) { $changes[] = TaskHistory::change('Tanggal mulai', $fmt($oldStart), $fmt($newStart)); }
                if ($oldEnd !== $newEnd) { $changes[] = TaskHistory::change('Tanggal selesai', $oldEnd ? $fmt($oldEnd) : '-', $fmt($newEnd)); }

                $hasQty = isset($data['quantity']) && $data['quantity'] !== null;
                $newQty = $hasQty ? (int) $data['quantity'] : null;
                if ($task->quantity !== $newQty) {
                    $changes[] = TaskHistory::change('Total selesai', $task->quantity !== null ? (string) $task->quantity : '-', $hasQty ? (string) $newQty : '-');
                }

                $dateUpdate += [
                    'worked_on' => $newStart, 'start_date' => $newStart, 'end_date' => $newEnd,
                    'quantity' => $newQty,
                ];
            }
        } elseif (isset($data['start_date'], $data['end_date'])) {
            $oldStart = $task->workedDate()->toDateString();
            $oldEnd = optional($task->endDate())->toDateString();
            $newStart = \Carbon\Carbon::parse($data['start_date'])->toDateString();
            $newEnd = \Carbon\Carbon::parse($data['end_date'])->toDateString();

            if ($oldStart !== $newStart) {
                $changes[] = TaskHistory::change('Tanggal mulai', $fmt($oldStart), $fmt($newStart));
            }
            if ($oldEnd !== $newEnd) {
                $changes[] = TaskHistory::change('Tanggal selesai', $oldEnd ? $fmt($oldEnd) : '-', $fmt($newEnd));
            }

            // Tanggal selesai setelah hari ini menjadi tenggat; selain itu tanpa tenggat.
            $newDeadline = WorkTask::deadlineFromEnd($newEnd);
            $oldDeadline = optional($task->deadline)->toDateString();
            if ($oldDeadline !== $newDeadline) {
                $changes[] = TaskHistory::change('Tenggat', $oldDeadline ? $fmt($oldDeadline) : '-', $newDeadline ? $fmt($newDeadline) : '-');
            }

            $dateUpdate = ['worked_on' => $newStart, 'start_date' => $newStart, 'end_date' => $newEnd, 'deadline' => $newDeadline];
        }

        if (isset($data['require_attachment']) && (bool) $task->require_attachment !== ($data['require_attachment'] === '1')) {
            $changes[] = TaskHistory::change('Bukti pengerjaan', $task->require_attachment ? 'Wajib melampirkan' : 'Opsional', $data['require_attachment'] === '1' ? 'Wajib melampirkan' : 'Opsional');
            $dateUpdate['require_attachment'] = $data['require_attachment'] === '1';
        }

        $task->update([
            'title' => trim($data['title']),
            'description' => trim($data['description']),
        ] + $dateUpdate);

        // Setiap pengeditan: status kembali "belum" (lampiran tetap tersimpan), dan perubahan statusnya ikut dicatat di riwayat.
        $statusMoves = $task->resetAssigneeStatuses();

        TaskHistory::record($task, $me, array_merge($changes, TaskHistory::statusChanges($task, $statusMoves)));

        flash()->success('Berhasil', 'Tugas diperbarui. Status kembali menjadi Belum, silakan ajukan tandai selesai lagi.');

        return redirect()->route('user.work-logs.show', $task);
    }

    /** Tambah lampiran pekerjaan: boleh banyak file dan/atau satu tautan. */
    public function storeAttachments(Request $request, WorkTask $task)
    {
        $mine = $this->workingAssignee($task);

        $request->validate($this->attachmentRules(), $this->attachmentMessages());

        if (! $request->hasFile('files') && ! $request->filled('link_url')) {
            return back()->withErrors(['files' => 'Pilih file atau isi tautan terlebih dahulu.']);
        }

        $count = $this->addAttachments(
            $task,
            $mine,
            (array) $request->file('files', []),
            $request->input('link_url') ?: null,
            $request->input('link_label') ?: null
        );

        flash()->success('Berhasil', $count . ' lampiran ditambahkan.');

        return redirect()->route('user.work-logs.show', $task);
    }

    public function destroyAttachment(WorkTask $task, WorkTaskAttachment $attachment)
    {
        $mine = $this->workingAssignee($task);

        abort_unless((int) $attachment->work_task_assignee_id === (int) $mine->id, 403);

        $attachment->load('assignee');
        $this->removeAttachment($task, $attachment);

        flash()->success('Berhasil', 'Lampiran dihapus.');

        return redirect()->route('user.work-logs.show', $task);
    }

    /** Peserta menambah referensi materi (file / tautan) pada detail tugas. Tidak mengubah status penyelesaian. */
    public function storeReferences(Request $request, WorkTask $task)
    {
        $me = auth()->user();
        abort_unless($task->canAddReferencesBy($me), 403);

        $count = $this->quickAddReferences($request, $task, $me);

        flash()->success('Berhasil', $count . ' referensi ditambahkan.');

        return redirect()->route('user.work-logs.show', $task);
    }

    /** Peserta hanya boleh menghapus referensi yang ia unggah sendiri. */
    public function destroyReference(WorkTask $task, WorkTaskReference $reference)
    {
        $me = auth()->user();
        abort_unless($task->canAddReferencesBy($me), 403);
        abort_unless((int) $reference->work_task_id === (int) $task->id, 404);
        abort_unless((int) $reference->uploaded_by === (int) $me->id, 403);

        $this->quickRemoveReference($task, $reference, $me);

        flash()->success('Berhasil', 'Referensi dihapus.');

        return redirect()->route('user.work-logs.show', $task);
    }

    /**
     * Batalkan tugas yang dicatat sendiri (pembuat atau rekan kolaborasi). Berlaku untuk seluruh pengerjanya:
     * tugas hilang dari halaman peserta tetapi tetap tampil di halaman mentor, yang bisa mengaktifkannya kembali.
     */
    public function cancel(WorkTask $task)
    {
        $me = auth()->user();
        abort_unless($task->isVisibleTo($me), 403);
        abort_unless($task->canBeCancelledBy($me), 403);

        $rows = $task->assignees()->with('user')->where('status', '!=', WorkTaskAssignee::SUDAH)->get();
        $moves = $task->cancelAssignees($rows);

        TaskHistory::record($task, $me, TaskHistory::statusChanges($task, $moves));

        flash()->success('Berhasil', 'Tugas dibatalkan. Tugas tidak lagi tampil di log pekerjaan Anda, namun tetap terlihat oleh mentor.');

        return redirect()->route('user.work-logs.index', ['month' => optional($task->endDate() ?: $task->workedDate())->format('Y-m')]);
    }

    /** Ajukan tandai selesai: status belum -> menunggu persetujuan. */
    public function submit(Request $request, WorkTask $task)
    {
        $me = auth()->user();
        $mine = $task->assignees()->where('user_id', $me->id)->firstOrFail();

        if ($mine->status !== WorkTaskAssignee::BELUM) {
            flash()->error('Gagal', 'Tugas ini sudah diajukan atau sudah selesai.');

            return redirect()->route('user.work-logs.show', $task);
        }

        $request->validate(['proof_note' => 'nullable|string|max:1000']);

        if ($task->require_attachment && $mine->attachments()->count() === 0) {
            return redirect()->route('user.work-logs.show', $task)
                ->withErrors(['attachments' => 'Tugas ini mewajibkan lampiran. Tambahkan minimal satu file atau tautan lebih dulu.']);
        }

        $targets = $task->is_self
            ? $task->assignees()->with('user')->where('status', WorkTaskAssignee::BELUM)->get()
            : collect([$mine->load('user')]);

        $moves = [];
        foreach ($targets as $target) {
            $moves[] = ['name' => optional($target->user)->name, 'old' => $target->status, 'new' => WorkTaskAssignee::MENUNGGU];
            $target->update([
                'status' => WorkTaskAssignee::MENUNGGU,
                'proof_note' => $request->input('proof_note') ?: null,
                'submitted_at' => now(),
                'review_note' => null,
            ]);
        }
        TaskHistory::record($task, $me, TaskHistory::statusChanges($task, $moves));

        flash()->success('Berhasil', 'Pengajuan selesai dikirim, menunggu persetujuan mentor.');

        return redirect()->route('user.work-logs.show', $task);
    }

    /** Tarik pengajuan: menunggu -> belum. Lampiran tetap tersimpan, bisa diajukan ulang. */
    public function withdraw(WorkTask $task)
    {
        $me = auth()->user();
        $mine = $task->assignees()->where('user_id', $me->id)->firstOrFail();

        if ($mine->status !== WorkTaskAssignee::MENUNGGU) {
            flash()->error('Gagal', 'Hanya pengajuan yang masih menunggu persetujuan yang bisa ditarik.');

            return redirect()->route('user.work-logs.show', $task);
        }

        // Tugas mandiri dikerjakan bersama: penarikan berlaku untuk seluruh kelompok yang masih menunggu.
        $targets = $task->is_self
            ? $task->assignees()->with('user')->where('status', WorkTaskAssignee::MENUNGGU)->get()
            : collect([$mine->load('user')]);

        $moves = [];
        foreach ($targets as $target) {
            $moves[] = ['name' => optional($target->user)->name, 'old' => $target->status, 'new' => WorkTaskAssignee::BELUM];
            $target->update(['status' => WorkTaskAssignee::BELUM, 'submitted_at' => null]);
        }
        TaskHistory::record($task, $me, TaskHistory::statusChanges($task, $moves));

        flash()->success('Berhasil', 'Pengajuan ditarik. Status kembali menjadi Belum.');

        return redirect()->route('user.work-logs.show', $task);
    }

    public function respond(Request $request, WorkTaskPartnerRequest $partnerRequest)
    {
        $me = auth()->user();

        abort_unless((int) $partnerRequest->to_user_id === (int) $me->id, 403);

        $data = $request->validate(['action' => 'required|in:accept,decline']);

        if ($partnerRequest->status !== WorkTaskPartnerRequest::PENDING) {
            flash()->error('Gagal', 'Permintaan ini sudah diproses.');

            return back();
        }

        if ($data['action'] === 'accept') {
            $owner = WorkTaskAssignee::where('work_task_id', $partnerRequest->work_task_id)
                ->where('user_id', $partnerRequest->from_user_id)->first();

            if ($owner && $owner->isCancelled()) {
                flash()->error('Gagal', 'Tugas ini sudah dibatalkan, permintaan tidak dapat diterima.');

                return back();
            }
        }

        DB::transaction(function () use ($partnerRequest, $data, $me) {
            if ($data['action'] === 'accept') {
                $creatorRow = WorkTaskAssignee::with('attachments')
                    ->where('work_task_id', $partnerRequest->work_task_id)
                    ->where('user_id', $partnerRequest->from_user_id)->first();

                $row = WorkTaskAssignee::firstOrCreate(
                    ['work_task_id' => $partnerRequest->work_task_id, 'user_id' => $me->id],
                    [
                        'status' => $creatorRow ? $creatorRow->status : WorkTaskAssignee::MENUNGGU,
                        'proof_note' => optional($creatorRow)->proof_note,
                        'submitted_at' => optional($creatorRow)->submitted_at,
                        'reviewed_at' => optional($creatorRow)->reviewed_at,
                        'reviewed_by' => optional($creatorRow)->reviewed_by,
                    ]
                );

                // Lampiran pembuat ikut muncul di akun teman (satu pekerjaan bersama).
                if ($row->wasRecentlyCreated && $creatorRow) {
                    $this->copyAttachments($creatorRow, $row);
                }
            }

            $partnerRequest->update([
                'status' => $data['action'] === 'accept' ? WorkTaskPartnerRequest::ACCEPTED : WorkTaskPartnerRequest::DECLINED,
                'responded_at' => now(),
            ]);
        });

        if ($partnerRequest->task) {
            TaskHistory::record($partnerRequest->task, $me, [TaskHistory::note(
                'Kolaborasi',
                ($data['action'] === 'accept' ? 'Bergabung: ' : 'Menolak undangan: ') . $me->name
            )]);
        }

        flash()->success('Berhasil', $data['action'] === 'accept'
            ? 'Permintaan diterima, tugas muncul di log pekerjaan Anda.'
            : 'Permintaan ditolak.');

        // Buka tab sesuai jenis tugas (proyek / harian).
        return redirect()->route('user.work-logs.index', ['type' => optional($partnerRequest->task)->type ?: WorkTask::TYPE_PROJECT]);
    }

    /** Baris penerima milik peserta ini; lampiran hanya bisa diubah selama belum "sudah". */
    private function workingAssignee(WorkTask $task): WorkTaskAssignee
    {
        $mine = $task->assignees()->where('user_id', auth()->id())->firstOrFail();

        abort_if($mine->status === WorkTaskAssignee::SUDAH, 403, 'Tugas sudah disetujui, lampiran tidak dapat diubah.');

        return $mine;
    }

    /** Daftar kategori aktivitas tugas harian milik divisi peserta (beserta jumlah tugas yang memakainya). */
    private function categoryPayload($divisionId): array
    {
        \App\Models\WorkCategory::seedDefaults($divisionId);

        return [
            'division_id' => (int) $divisionId,
            'division_name' => optional(\App\Models\Division::find($divisionId))->name,
            'categories' => \App\Models\WorkCategory::where('division_id', $divisionId)->orderBy('name')->get()->map(function ($c) {
                $uses = WorkTask::where('type', WorkTask::TYPE_DAILY)->where('category', $c->name)
                    ->whereHas('assignees.user', function ($q) use ($c) {
                        $q->where('users.division_id', $c->division_id);
                    })->count();

                return ['name' => $c->name, 'uses' => $uses];
            })->all(),
        ];
    }

    /** Kategori divisi peserta (untuk popup "Atur kategori" di halaman Log Pekerjaan). */
    public function categories()
    {
        $divisionId = (int) auth()->user()->division_id;
        if (! $divisionId) {
            return response()->json(['message' => 'Divisi Anda belum diatur, hubungi admin.'], 422);
        }

        return response()->json($this->categoryPayload($divisionId));
    }

    /**
     * Peserta menambah kategori aktivitas tugas harian untuk divisinya. Kategori disimpan per divisi,
     * sehingga langsung tersedia juga bagi teman satu divisi dan mentor divisi tersebut.
     * Mengubah nama atau menghapus kategori tetap hanya untuk mentor/admin.
     */
    public function storeCategory(Request $request)
    {
        $divisionId = (int) auth()->user()->division_id;
        if (! $divisionId) {
            return response()->json(['message' => 'Divisi Anda belum diatur, hubungi admin.'], 422);
        }

        $name = trim(preg_replace('/\s+/', ' ', (string) $request->input('name')));
        $request->merge(['name' => $name]);
        $request->validate([
            'name' => ['required', 'string', 'max:40'],
        ], [
            'name.required' => 'Nama kategori wajib diisi.',
            'name.max' => 'Nama kategori maksimal 40 karakter.',
        ]);

        // Divisi yang belum punya daftar memakai kategori standar; isi dulu agar kategori standar tidak hilang.
        \App\Models\WorkCategory::seedDefaults($divisionId);

        $exists = \App\Models\WorkCategory::where('division_id', $divisionId)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();
        if ($exists) {
            return response()->json(['message' => 'Kategori ini sudah ada.', 'errors' => ['name' => ['Kategori "' . $exists->name . '" sudah ada di divisi Anda.']]], 422);
        }

        \App\Models\WorkCategory::create(['division_id' => $divisionId, 'name' => $name]);

        return response()->json($this->categoryPayload($divisionId));
    }

    private function attachmentRules(): array
    {
        return [
            'files' => 'nullable|array|max:10',
            'files.*' => 'file|max:10240|mimes:' . self::PROOF_MIMES,
            'link_url' => 'nullable|url|max:500',
            'link_label' => 'nullable|string|max:120',
        ];
    }

    private function attachmentMessages(): array
    {
        return [
            'files.max' => 'Maksimal 10 file sekali unggah.',
            'files.*.max' => 'Ukuran tiap file maksimal 10 MB.',
            'files.*.mimes' => 'Format file harus jpg, png, webp, gif, pdf, doc, xls, ppt, atau zip.',
            'files.*.uploaded' => 'File gagal diunggah. Pastikan ukuran tidak melebihi batas server.',
            'link_url.url' => 'Tautan harus diawali http:// atau https://.',
        ];
    }

    /** Teman satu divisi (aktif), selain diri sendiri. */
    private function partnerCandidates(User $me)
    {
        if (! $me->division_id) {
            return collect();
        }

        return User::peserta()
            ->where('division_id', $me->division_id)
            ->where('users.id', '!=', $me->id)
            ->where(function ($q) {
                $q->whereNull('is_active')->orWhere('is_active', 1);
            })
            ->with(['division', 'mentor'])
            ->orderByName()
            ->get();
    }
}
