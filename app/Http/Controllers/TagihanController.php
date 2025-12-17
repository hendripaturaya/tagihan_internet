<?php

namespace App\Http\Controllers;

use App\Models\Kas;
use App\Models\Tagihan;
use App\Models\Pelanggan;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Barryvdh\DomPDF\Facade\Pdf;
use Midtrans\Snap;
use Midtrans\Config;

class TagihanController extends Controller
{
    public function index(Request $request)
    {
        $search = $request->search;
        $bulan = $request->bulan;
        $tahun = $request->tahun;

        $namaBulan = [
            1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
            5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
            9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember'
        ];

        $tahunList = Tagihan::select('tahun')
            ->distinct()
            ->orderBy('tahun', 'desc')
            ->pluck('tahun');

        $tagihans = Tagihan::with(['pelanggan.user', 'pelanggan.data_paket'])
            ->when($search, fn($query) =>
                $query->whereHas('pelanggan', fn($q) =>
                    $q->where('nama_pelanggan', 'like', "%$search%")
                )
            )
            ->when($bulan, fn($query) => $query->where('bulan', $bulan))
            ->when($tahun, fn($query) => $query->where('tahun', $tahun))
            ->orderByRaw("FIELD(status, 'Belum Lunas', 'Lunas')")
            ->orderByDesc('tahun')
            ->orderByDesc('bulan')
            ->paginate(5)
            ->withQueryString();

        return view('tagihan.index', compact('tagihans', 'namaBulan', 'tahunList'));
    }

    public function create()
    {
        $pelanggans = Pelanggan::with('data_paket')->get();
        return view('tagihan.create', compact('pelanggans'));
    }

    public function store(Request $request)
    {
        $request->validate([
            'bulan' => 'required|numeric|min:1|max:12',
            'tahun' => 'required|numeric|min:2000',
        ]);

        $pelanggans = Pelanggan::with('data_paket', 'user')->get();

        foreach ($pelanggans as $pelanggan) {
            $cek = Tagihan::where('id_pelanggan', $pelanggan->id_pelanggan)
                ->where('bulan', $request->bulan)
                ->where('tahun', $request->tahun)
                ->first();

            if (!$cek) {
                Tagihan::create([
                    'id_pelanggan' => $pelanggan->id_pelanggan,
                    'bulan' => $request->bulan,
                    'tahun' => $request->tahun,
                    'jumlah' => $pelanggan->data_paket->harga,
                    'status' => 'Belum Lunas'
                ]);

                if ($pelanggan->no_telp && $pelanggan->user) {
                    $no = preg_replace('/^0/', '62', $pelanggan->no_telp);

                    $message = "🌐 Halo {$pelanggan->user->nama_user}, pelanggan setia *Lilik.net*!\n\n"
                        . "📦 Paket: {$pelanggan->data_paket->nama_paket}\n"
                        . "💰 Tagihan: *Rp" . number_format($pelanggan->data_paket->harga, 0, ',', '.') . "*\n"
                        . "📅 Periode: *{$request->bulan}/{$request->tahun}*\n"
                        . "📌 Status: *Belum Lunas*\n\n"
                        . "Mohon segera melakukan pembayaran 🙏";

                    Http::withHeaders([
                        'Authorization' => config('services.fonnte.token')
                    ])->asForm()->post('https://api.fonnte.com/send', [
                        'target' => $no,
                        'message' => $message,
                        'countryCode' => '62'
                    ]);
                }
            }
        }

        return redirect()->route('tagihan.index')->with('success', 'Tagihan berhasil dibuat & dikirim.');
    }

    public function updateStatus($id)
    {
        $tagihan = Tagihan::with('pelanggan.user')->findOrFail($id);
        $tagihan->update(['status' => 'Lunas']);

        Kas::firstOrCreate(
            ['keterangan' => "Pembayaran tagihan oleh {$tagihan->pelanggan->user->nama_user} (Tagihan ID: {$tagihan->id})"],
            ['tanggal' => now(), 'kas_masuk' => $tagihan->jumlah, 'kas_keluar' => 0]
        );

        if ($tagihan->pelanggan->no_telp) {
            $no = preg_replace('/^0/', '62', $tagihan->pelanggan->no_telp);

            Http::withHeaders([
                'Authorization' => config('services.fonnte.token')
            ])->asForm()->post('https://api.fonnte.com/send', [
                'target' => $no,
                'message' => "✅ Pembayaran Anda telah *LUNAS*. Terima kasih 🙏",
                'countryCode' => '62'
            ]);
        }

        return back()->with('success', 'Status diperbarui & notifikasi dikirim.');
    }

    public function kirimwa($id)
    {
        $tagihan = Tagihan::with(['pelanggan.user', 'pelanggan.data_paket'])->findOrFail($id);
        $no = preg_replace('/^0/', '62', $tagihan->pelanggan->no_telp);

        Http::withHeaders([
            'Authorization' => config('services.fonnte.token')
        ])->asForm()->post('https://api.fonnte.com/send', [
            'target' => $no,
            'message' => "🔔 Reminder tagihan *Rp" . number_format($tagihan->jumlah, 0, ',', '.') . "*",
            'countryCode' => '62'
        ]);

        return back()->with('success', 'Reminder WhatsApp dikirim.');
    }

    public function cetak($id)
    {
        $tagihan = Tagihan::with(['pelanggan.user', 'pelanggan.data_paket'])->findOrFail($id);
        $pdf = Pdf::loadView('tagihan.cetak', compact('tagihan'));
        return $pdf->stream('tagihan.pdf');
    }

    public function payWithMidtrans($id)
    {
        $tagihan = Tagihan::with('pelanggan.user')->findOrFail($id);

        // Konfigurasi Midtrans
        Config::$serverKey = config('midtrans.server_key');
        Config::$clientKey = config('midtrans.client_key');
        Config::$isProduction = config('midtrans.is_production');
        Config::$isSanitized = true;
        Config::$is3ds = true;

        $orderId = 'TAGIHAN-' . $tagihan->id . '-' . time();

        $transaction_details = [
            'order_id'     => $orderId,
            'gross_amount' => $tagihan->jumlah,
        ];

        $customer_details = [
            'first_name' => optional($tagihan->pelanggan->user)->nama_user,
            'email'      => optional($tagihan->pelanggan->user)->email ?? 'guest@email.com',
            'phone'      => $tagihan->pelanggan->no_telp,
        ];

        $snap_token = Snap::getSnapToken([
            'transaction_details' => $transaction_details,
            'customer_details'    => $customer_details,
        ]);

        // Simpan order_id ke database
        $tagihan->order_id = $orderId;
        $tagihan->save();

        return view('tagihan.bayar', compact('snap_token', 'tagihan'));
    }

    public function bayarManual($id)
    {
        $tagihan = Tagihan::with(['pelanggan.user', 'pelanggan.data_paket'])->findOrFail($id);

        if (!$tagihan->pelanggan || !$tagihan->pelanggan->no_telp) {
            return back()->with('error', 'Nomor telepon pelanggan tidak tersedia.');
        }

        $no = preg_replace('/^0/', '62', $tagihan->pelanggan->no_telp);

        $message = "💡 Halo {$tagihan->pelanggan->user->nama_user}, pelanggan *Lilik.net*!\n\n"
            . "Berikut rincian tagihan Anda:\n"
            . "📦 Paket: {$tagihan->pelanggan->data_paket->nama_paket}\n"
            . "💳 Jumlah: *Rp" . number_format($tagihan->jumlah, 0, ',', '.') . "*\n"
            . "📅 Periode: *{$tagihan->bulan} / {$tagihan->tahun}*\n\n"
            . "Silakan lakukan pembayaran ke rekening berikut:\n"
            . "🏦 *BCA 123456789 a.n. Admin Lilik.net*\n\n"
            . "Setelah transfer, mohon kirim bukti pembayaran ke admin.\n🙏";

        Http::withHeaders([
            'Authorization' => config('services.fonnte.token')
        ])->asForm()->post('https://api.fonnte.com/send', [
            'target' => $no,
            'message' => $message,
            'countryCode' => '62'
        ]);

        return back()->with('success', 'Instruksi pembayaran manual berhasil dikirim via WhatsApp.');
    }


}
