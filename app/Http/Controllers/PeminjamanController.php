<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\User;
use App\Models\Peminjaman;
use App\Models\Alat;
use Illuminate\Support\Facades\DB;
use App\Traits\LogsActivity;


class PeminjamanController extends Controller
{
    use LogsActivity;
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $this->logView('Peminjaman', 'Mengakses halaman daftar peminjaman');
        
        $peminjamans = Peminjaman::with(['user', 'alat'])->latest()->get();
        return view('peminjaman.index', compact('peminjamans'));
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        $users = User::all();
        $alats = Alat::where('stok', '>', 0)->get();
        return view('peminjaman.create', compact('users', 'alats'));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $request->validate([
            'user_id' => 'required|exists:users,id',
            'alat_id' => 'required|exists:alats,id',
            'jumlah' => 'required|integer|min:1',
            'tanggal_peminjaman' => 'required|date',
            'tanggal_pengembalian_rencana' => 'required|date',
        ]);

        $alat = Alat::findOrFail($request->alat_id);

        if ($alat->stok < $request->jumlah) {
            return back()->with('error', 'Stok alat tidak mencukupi!');
        }

        // Logic stok: kurangi jika status dipinjam/disetujui? 
        // Simpelnya: Kurangi stok saat dibuat.
        $alat->decrement('stok', $request->jumlah);

        $peminjaman = Peminjaman::create([
            'user_id' => $request->user_id,
            'alat_id' => $request->alat_id,
            'jumlah' => $request->jumlah,
            'tanggal_peminjaman' => $request->tanggal_peminjaman,
            'tanggal_pengembalian_rencana' => $request->tanggal_pengembalian_rencana,
            'status' => 'menunggu', // Default status
            'petugas_id' => auth()->id(), 
            'status_denda' => 'tidak_ada',
            'denda' => 0
        ]);
        
        $user = User::find($request->user_id);
        $this->logCreate('Peminjaman', "Membuat peminjaman untuk {$user->name}, alat: {$alat->nama_alat}, jumlah: {$request->jumlah}");

        return redirect()->route('peminjaman.index')->with('success', 'Peminjaman berhasil ditambahkan!');
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(string $id)
    {
        $peminjaman = Peminjaman::findOrFail($id);
        $users = User::all();
        // Disarankan tidak mengubah alat saat edit untuk validasi stok yang sederhana, 
        // tapi jika diminta edit, sebaiknya hapus & buat baru.
        // Di sini kita hanya edit status/tanggal.
        return view('peminjaman.edit', compact('peminjaman', 'users'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        $request->validate([
            'user_id' => 'required|exists:users,id',
            'tanggal_peminjaman' => 'required|date',
            'tanggal_pengembalian_rencana' => 'required|date',
            'tanggal_pengembalian_aktual' => 'nullable|date',
            'status' => 'required|in:menunggu,ditolak,disetujui,dipinjam,dikembalikan',
        ]);

        $peminjaman = Peminjaman::findOrFail($id);
        $alat = Alat::findOrFail($peminjaman->alat_id);
        
        // Ambil data dari request
        $data = [
            'user_id' => $request->user_id,
            'tanggal_peminjaman' => $request->tanggal_peminjaman,
            'tanggal_pengembalian_rencana' => $request->tanggal_pengembalian_rencana,
            'tanggal_pengembalian_aktual' => $request->tanggal_pengembalian_aktual,
            'status' => $request->status,
        ];

        // Hitung Ulang Denda jika Tanggal Kembali Aktual Diisi
        if ($request->filled('tanggal_pengembalian_aktual')) {
            $tglRencana = \Carbon\Carbon::parse($request->tanggal_pengembalian_rencana);
            $tglAktual = \Carbon\Carbon::parse($request->tanggal_pengembalian_aktual);

            if ($tglAktual->gt($tglRencana)) {
                $telatHari = $tglAktual->diffInDays($tglRencana);
                $denda = $telatHari * $alat->denda_per_hari;
                
                $data['denda'] = $denda;
                $data['status_denda'] = 'terkena_denda';
            } else {
                $data['denda'] = 0;
                $data['status_denda'] = 'tidak_ada';
            }
        } else {
            // Jika tanggal aktual kosong (misal status diubah jadi dipinjam lagi), reset denda
            $data['denda'] = 0;
            $data['status_denda'] = 'tidak_ada';
        }

        $peminjaman->update($data);
        
        $user = User::find($request->user_id);
        $this->logUpdate('Peminjaman', "Mengubah peminjaman {$user->name}, status: {$request->status}, denda: Rp " . number_format($data['denda'] ?? 0));

        return redirect()->route('peminjaman.index')->with('success', 'Peminjaman diperbarui. Denda dihitung otomatis.');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        $peminjaman = Peminjaman::findOrFail($id);
        
        // Kembalikan stok
        $alat = Alat::findOrFail($peminjaman->alat_id);
        $alat->increment('stok', $peminjaman->jumlah);

        $user = User::find($peminjaman->user_id);
        $namaAlat = $alat->nama_alat;
        
        $peminjaman->delete();
        
        $this->logDelete('Peminjaman', "Menghapus peminjaman {$user->name}, alat: {$namaAlat}");
        
        return redirect()->route('peminjaman.index')->with('success', 'Peminjaman berhasil dihapus');
    }

    public function updateStatus(Request $request, $id) 
    {
        $peminjaman = Peminjaman::findOrFail($id);

        // Case: Bayar Denda
        if ($request->has('status_denda') && $request->status_denda == 'denda_lunas') {
            $peminjaman->update(['status_denda' => 'denda_lunas']);
            
            $user = User::find($peminjaman->user_id);
            $this->logActivity('Pembayaran denda', 'Peminjaman', "User {$user->name} membayar denda Rp " . number_format($peminjaman->denda));
            
            return back()->with('success', 'Denda berhasil dibayar!');
        }

        $request->validate([
            'status' => 'required|in:menunggu,ditolak,disetujui,dipinjam,dikembalikan',
        ]);

        $oldStatus = $peminjaman->status;
        $newStatus = $request->status;

        if ($oldStatus == $newStatus) {
            return back();
        }

        $alat = Alat::findOrFail($peminjaman->alat_id);

        // -- LOGIKA CREATE AWAL: Stok berkurang, Status = Menunggu --

        // 1. SETUJUI (Menunggu -> Dipinjam)
        // Stok: TIDAK BERUBAH (Karena sudah dikurangi saat create/booking)
        if ($oldStatus == 'menunggu' && $newStatus == 'dipinjam') {
            // Validasi: Pastikan tombol "Setujui" yang diklik
        }

        // 2. TOLAK (Menunggu -> Ditolak)
        // Stok: KEMBALI (Cancel booking)
        elseif ($oldStatus == 'menunggu' && $newStatus == 'ditolak') {
            $alat->increment('stok', $peminjaman->jumlah);
        }

        // 3. KEMBALIKAN (Dipinjam -> Dikembalikan)
        // Stok: KEMBALI
        // Denda: Hitung otomatis
        elseif ($newStatus == 'dikembalikan') {
            $alat->increment('stok', $peminjaman->jumlah);
            
            $peminjaman->tanggal_pengembalian_aktual = date('Y-m-d');
            
            // Hitung Denda
            $tglRencana = \Carbon\Carbon::parse($peminjaman->tanggal_pengembalian_rencana);
            $tglAktual = \Carbon\Carbon::parse($peminjaman->tanggal_pengembalian_aktual);

            if ($tglAktual->gt($tglRencana)) {
                $telatHari = $tglAktual->diffInDays($tglRencana);
                $denda = $telatHari * $alat->denda_per_hari;
                
                $peminjaman->denda = $denda;
                $peminjaman->status_denda = 'terkena_denda';
            } else {
                $peminjaman->denda = 0;
                $peminjaman->status_denda = 'tidak_ada';
            }
        }

        // 4. Case batal tolak/kembali (Ditolak/Dikembalikan -> Menunggu/Dipinjam) 
        // Admin salah klik? Stok harus ditarik lagi.
        elseif (in_array($oldStatus, ['ditolak', 'dikembalikan']) && in_array($newStatus, ['menunggu', 'dipinjam'])) {
            if ($alat->stok < $peminjaman->jumlah) {
                return back()->with('error', 'Stok tidak cukup untuk membatalkan pengembalian/penolakan.');
            }
            $alat->decrement('stok', $peminjaman->jumlah);
            
            // Reset denda jika dibatalkan
            $peminjaman->denda = 0;
            $peminjaman->status_denda = 'tidak_ada';
            $peminjaman->tanggal_pengembalian_aktual = null;
        }

        $peminjaman->status = $newStatus;
        $peminjaman->save();
        
        $user = User::find($peminjaman->user_id);
        $statusText = [
            'menunggu' => 'Menunggu',
            'ditolak' => 'Ditolak',
            'dipinjam' => 'Dipinjam',
            'dikembalikan' => 'Dikembalikan'
        ];
        $this->logActivity(
            "Perubahan status peminjaman: {$statusText[$oldStatus]} → {$statusText[$newStatus]}",
            'Peminjaman',
            "User: {$user->name}, Alat: {$alat->nama_alat}" . ($newStatus == 'dikembalikan' && $peminjaman->denda > 0 ? ", Denda: Rp " . number_format($peminjaman->denda) : '')
        );

        return back()->with('success', 'Status berhasil diperbarui!');
    }

    public function print()
    {
        $peminjamans = Peminjaman::with(['user', 'alat'])->latest()->get();
        return view('peminjaman.print', compact('peminjamans'));
    }
}
