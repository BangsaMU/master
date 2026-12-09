<?php

namespace Bangsamu\Master\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Gallery;
use App\Models\Requisition;
use App\Models\Routing;
use App\Models\User;
use App\Models\UserDetail;
use Bangsamu\LibraryClay\Controllers\LibraryClayController;
use Bangsamu\Master\Contracts\UserMediaResolver;
use Bangsamu\Master\Services\AnnotationLaunchTokenService;
use Bangsamu\Master\Services\AnnotationStampService;
use Bangsamu\Master\Services\SchemaColumns;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Session;
// jika punya routing skema dari spb enl contohnya
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Image;
use Mpdf\Mpdf;
use setasign\Fpdi\Tcpdf\Fpdi;

class ApiAnnotationController extends Controller
{
    public function viewer(Request $request)
    {
        return view('viewer');
    }

    public function getFileData(Request $request)
    {
        try {
            $file = DB::table('ma_file_manager')
                ->select('id', 'file_url', 'file_name')
                ->where('file_url', $request->file_url)
                ->first();

            $file_url = $request->file_url;
            $file_url_arr = explode('/', $file_url);
            $file_name = str_replace('.pdf', '', $file_url_arr[count($file_url_arr) - 1]);

            if (empty($file)) {

                $file_new = DB::table('ma_file_manager')->insert([
                    'file_url' => $file_url,
                    'file_name' => $file_name,
                ]);

                $data = [
                    'success' => true,
                    'message' => 'Success added data!',
                    'data' => $file_new,
                ];
            } else {
                $data = [
                    'success' => true,
                    'message' => 'Success!',
                    'data' => $file,
                ];
            }

            $parsedUrl = parse_url($file_url);
            $host_url = $parsedUrl['host'] ?? '';
            $sub_folder = str_replace('.', '-', $host_url);

            $path = storage_path('app/public/'.$sub_folder);

            if (! file_exists($path)) {
                mkdir($path, 0777, true);
            }

            $data['data']->sub_folder = $sub_folder;

            $filePath = $sub_folder.'/'.$file_name.'-'.$file->id.'.pdf';
            if (! Storage::disk('public')->exists($filePath)) {
                $response = Http::get($file_url);

                if ($response->successful()) {
                    Storage::disk('public')->put($filePath, $response->body());
                    chmod(Storage::disk('public')->path($filePath), 0777);
                }
            }
        } catch (\Throwable $th) {
            $data = [
                'success' => false,
                'message' => 'Theres something an error!',
            ];
        }

        return response()->json($data);
    }

    public function normalizeLineBreaks($text)
    {
        if (! is_string($text) || trim($text) === '') {
            return ''; // jika bukan string atau kosong
        }

        // 1. Normalisasi semua variasi <br> jadi \n
        $text = preg_replace('/<br\s*\/?>/i', "\n", $text);

        // 2. Ganti \r\n atau \r jadi \n biar konsisten
        $text = str_replace(["\r\n", "\r"], "\n", $text);

        // 3. Hilangkan newline ganda (jadi 1 baris kosong saja)
        $text = preg_replace("/\n{2,}/", "\n", $text);

        // 4. Trim spasi dan newline di awal/akhir
        return trim($text);
    }

    public function wrapText($fontSize, $angle, $fontPath, $text, $maxWidth)
    {
        // Ganti <br> menjadi newline agar bisa diproses sama
        $text = str_replace(['<br>', '<br/>', '<br />'], "\n", $text);

        // Pisah berdasarkan baris manual
        $paragraphs = preg_split('/\r\n|\r|\n/', trim($text));
        $lines = [];
        $tolerance = 3; // pixel toleransi kecil biar gak cepet turun

        foreach ($paragraphs as $paragraph) {
            $words = preg_split('/\s+/', trim($paragraph));
            $currentLine = '';

            foreach ($words as $word) {
                $testLine = trim($currentLine.' '.$word);

                // hitung lebar teks aktual
                $bbox = imagettfbbox($fontSize, $angle, $fontPath, $testLine);
                $textWidth = abs($bbox[4] - $bbox[0]);

                // Jika melebihi maxWidth, turun baris
                if ($textWidth > ($maxWidth - $tolerance)) {
                    if ($currentLine !== '') {
                        $lines[] = trim($currentLine);
                    }
                    $currentLine = $word;
                } else {
                    $currentLine = $testLine;
                }
            }

            // Tambahkan sisa baris terakhir dari paragraph
            if (trim($currentLine) !== '') {
                $lines[] = trim($currentLine);
            }

            // Tambahkan baris kosong di akhir <br>
            $lines[] = '';
        }

        // Hapus baris kosong terakhir kalau berlebihan
        if (end($lines) === '') {
            array_pop($lines);
        }

        $lines = array_filter($lines, fn ($v) => trim($v) !== '');
        $lines = array_values($lines); // reset index ke 0,1,2,...

        return $lines;
    }

    public function loadImageOLD($imagePath)
    {
        if (! file_exists($imagePath)) {
            throw new \Exception("File tidak ditemukan: $imagePath");
        }

        $imageType = exif_imagetype($imagePath); // Deteksi tipe file

        switch ($imageType) {
            case IMAGETYPE_JPEG:
                return imagecreatefromjpeg($imagePath);
            case IMAGETYPE_PNG:
                return imagecreatefrompng($imagePath);
            case IMAGETYPE_GIF:
                return imagecreatefromgif($imagePath);
            case IMAGETYPE_WEBP:
                return imagecreatefromwebp($imagePath);
            default:
                throw new \Exception("Format gambar tidak didukung: $imagePath");
        }
    }

    public function loadImage($imagePath)
    {
        if (! file_exists($imagePath)) {
            throw new \Exception("File tidak ditemukan: $imagePath");
        }

        $imageInfo = getimagesize($imagePath);

        if ($imageInfo === false) {
            throw new \Exception('Tidak dapat membaca informasi gambar.');
        }

        $mime = $imageInfo['mime'];

        switch ($mime) {
            case 'image/jpeg':
                // return imagecreatefromjpeg($imagePath);
                $imagePathPNG = self::convertJPGtoPNGWithTransparency($imagePath);

                return imagecreatefrompng($imagePathPNG);
            case 'image/png':
                return imagecreatefrompng($imagePath);
            case 'image/gif':
                return imagecreatefromgif($imagePath);
            case 'image/webp':
                return imagecreatefromwebp($imagePath);
            default:
                throw new \Exception("Format gambar tidak didukung: $mime");
        }
    }

    public function convertJPGtoPNGWithTransparency($inputFile, $outputFile = null)
    {
        if (! file_exists($inputFile)) {
            throw new \Exception("File tidak ditemukan: $inputFile");
        }
        if (empty($pgnfFile)) {
            $pathinfo = pathinfo($inputFile);
            $outputFile = $pathinfo['dirname'].'/'.$pathinfo['filename'].'.png';

            return $outputFile;
            // dd( $outputFile ,pathinfo($inputFile.'.jpg'),$inputFile);
        }
        // Load gambar JPG
        $image = imagecreatefromjpeg($inputFile);
        if (! $image) {
            throw new \Exception('Gagal memuat gambar JPG');
        }

        // Dapatkan ukuran gambar
        $width = imagesx($image);
        $height = imagesy($image);

        // Buat gambar PNG dengan transparansi
        $transparentImage = imagecreatetruecolor($width, $height);
        imagesavealpha($transparentImage, true);
        $transparentColor = imagecolorallocatealpha($transparentImage, 255, 255, 255, 127);
        imagefill($transparentImage, 0, 0, $transparentColor);

        // Salin gambar dari JPG ke PNG dengan transparansi
        imagecopy($transparentImage, $image, 0, 0, 0, 0, $width, $height);

        // Konversi warna putih menjadi transparan
        for ($x = 0; $x < $width; $x++) {
            for ($y = 0; $y < $height; $y++) {
                $pixelColor = imagecolorat($image, $x, $y);
                $colors = imagecolorsforindex($image, $pixelColor);

                // Jika warna mendekati putih, buat transparan
                if ($colors['red'] > 200 && $colors['green'] > 200 && $colors['blue'] > 200) {
                    imagesetpixel($transparentImage, $x, $y, $transparentColor);
                }
            }
        }

        // Simpan hasil ke file PNG
        imagepng($transparentImage, $outputFile);

        // Hapus gambar dari memori
        imagedestroy($image);
        imagedestroy($transparentImage);

        return $outputFile;
    }

    public function getTokenIdOrEmail($token = null)
    {
        $launchTokens = app(AnnotationLaunchTokenService::class);

        // token launch dari route annotation.open: cek expiry, file, dan session server-side
        if ($launchTokens->isLaunchToken($token)) {
            return $launchTokens->resolveUser($token, request()->input('file_name')) ?? abort(401, 'Unauthorized');
        }

        // tanpa token jangan sampai cocok ke user yang api_token-nya null
        if (empty($token) || ! $launchTokens->acceptsLegacyToken()) {
            abort(401, 'Unauthorized');
        }

        $user = user::where('api_token', $token)->first() ?? null;
        if ($user === null) {
            $user = User::whereRaw('MD5(email) = ?', [$token])->first() ?? abort(401);
        }

        return $user;
    }

    public function getSignatureWithTimeStamp($signature_path, $request)
    {
        $token = $request->token;
        $user = $this->getImageTokenUser($token);
        $name = $user->name;

        // Cek apakah file tanda tangan ada
        if (! file_exists($signature_path)) {
            abort(403, 'Signature file not found.');
        }

        // Ambil waktu saat ini
        $currentTime = $request->currentTime ?? date('Y-m-d H:i:s');
        $strtotime = strtotime(base64_decode($currentTime));

        // Konversi Pemisah tanggal dan jam
        $pemisahDate = ' ';
        $annotation_timestamp = LibraryClayController::getSettingByCategory('annotation_timestamp');
        if ($annotation_timestamp) {
            $pemisahDate = $annotation_timestamp['dateSeparator'] ?? ' ';
        }

        $dateFormat = date('d M Y', $strtotime).$pemisahDate.date('H:i:s', $strtotime);
        // dd($dateFormat);
        // Simpan gambar dengan timestamp
        $outputPath = '/tmp/ttd_with_timestamp'.basename($signature_path).$dateFormat.'.png';
        if ($request->input('refresh') == 1 && file_exists($outputPath)) {
            // dd(1,$outputPath,unlink($outputPath));
            $unlink = unlink($outputPath);
            log::info('getSignatureWithTimeStampKanan refresh:: unlink('.$outputPath.')'.$unlink);
        } elseif (file_exists($outputPath) && empty($request->debug == 1)) {
            return $outputPath;
        }

        try {
            // Muat gambar tanda tangan asli
            $signatureImage = self::loadImage($signature_path);
        } catch (\Exception $e) {
            exit('Error: '.$e->getMessage());
        }

        // Dapatkan dimensi gambar asli
        $originalWidth = imagesx($signatureImage);
        $originalHeight = imagesy($signatureImage);

        // Buat canvas baru dengan ukuran yang sama
        // $canvas = imagecreatetruecolor($originalWidth, $originalHeight);
        $canvasWidth = $originalWidth; // Dobel lebar untuk ruang teks
        $canvasHeight = $originalHeight;
        $canvas = imagecreatetruecolor($canvasWidth, $canvasHeight);

        // Set background transparan
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
        imagefill($canvas, 0, 0, $transparent);
        imagealphablending($canvas, true);

        // Copy gambar signature ke canvas (posisi paling atas)
        imagecopy($canvas, $signatureImage, 0, 0, 0, 0, $originalWidth, $originalHeight);

        // Konversi tanda tangan ke warna yang diinginkan
        $annotation_sign = LibraryClayController::getSettingByCategory('annotation_sign');
        if ($annotation_sign) {
            $hex = $annotation_sign['color'] ?? '#000000';
            [$r, $g, $b] = sscanf($hex, '#%02x%02x%02x');
            imagefilter($canvas, IMG_FILTER_COLORIZE, $r, $g, $b);
        }

        // Tentukan warna teks (hitam)
        $textColor = imagecolorallocate($canvas, 0, 0, 0);

        // // Tentukan ukuran font berdasarkan lebar gambar
        // $fontSize = 5 / 100 * $originalWidth;
        // $fontSize2 = 7 / 100 * $originalWidth;

        // PERBAIKAN: Font size yang lebih besar dan perhitungan yang benar
        $fontSize = max(12, ($originalWidth * 5) / 100); // Minimal 12px
        $fontSize2 = max(14, ($originalWidth * 7) / 100); // Minimal 14px

        // Path font
        $fontPath = storage_path('/fonts/'.config('AnnotationConfig.main.font', 'arial.ttf'));

        // Posisi untuk timestamp (di bagian bawah)
        $timestampX = 10;
        $timestampY = $originalHeight - 60; // Jarak dari bawah untuk timestamp

        // Tambahkan timestamp ke canvas
        // imagettftext($canvas, $fontSize, 0, $timestampX, $timestampY, $textColor, $fontPath, $dateFormat);

        // Wrap text untuk timestamp jika terlalu panjang
        $maxTextWidth = $originalWidth - 20; // Lebar area teks

        $rightSectionX = 10; // 10px margin dari signature
        $timestampLines = self::wrapText($fontSize, 0, $fontPath, $dateFormat, $maxTextWidth);

        // Tambahkan timestamp ke canvas per baris
        foreach ($timestampLines as $i => $line) {
            $lineY = $timestampY + ($i * ($fontSize + 8));
            imagettftext($canvas, $fontSize, 0, $rightSectionX, $lineY, $textColor, $fontPath, $line);
        }

        // Posisi untuk nama (di bawah timestamp)
        // $nameY = $originalHeight - 30; // Lebih ke bawah dari timestamp
        $nameY = $timestampY + (count($timestampLines) * ($fontSize + 8)) + 7;
        $maxWidth = $originalWidth - 20;

        $nameLines = self::wrapText($fontSize2, 0, $fontPath, $name, $maxWidth);

        // // Tulis nama per baris
        // foreach ($nameLines as $i => $line) {
        //     $lineY = $nameY + ($i * ($fontSize2 + 5));
        //     // Pastikan teks tidak keluar dari canvas
        //     if ($lineY < $originalHeight - 10) {
        //         imagettftext($canvas, $fontSize2, 0, 10, $lineY, $textColor, $fontPath, $line);
        //     }
        // }
        // Tulis nama per baris
        foreach ($nameLines as $i => $line) {
            $lineY = $nameY + ($i * ($fontSize2 + 8));
            // Pastikan teks tidak keluar dari canvas
            // if ($lineY < $canvasHeight - 20) {
            imagettftext($canvas, $fontSize2, 0, 10, $lineY, $textColor, $fontPath, $line);
            // }
        }

        // Simpan hasil ke file
        imagepng($canvas, $outputPath);

        // Hapus resource gambar dari memori
        imagedestroy($signatureImage);
        imagedestroy($canvas);

        return $outputPath;
    }

    public function getSignatureWithTimeStampKanan($signature_path, $request)
    {
        $token = $request->token;
        $user = $this->getImageTokenUser($token);
        $name = $user->name;

        // Cek apakah file tanda tangan ada
        if (! file_exists($signature_path)) {
            abort(403, 'Signature file not found.');
        }

        // Ambil waktu saat ini
        $currentTime = $request->currentTime ?? date('Y-m-d H:i:s');
        $strtotime = strtotime(base64_decode($currentTime));
        // Konversi Pemisah tanggal dan jam
        $pemisahDate = ' ';
        $annotation_timestamp = LibraryClayController::getSettingByCategory('annotation_timestamp');
        if ($annotation_timestamp) {
            $pemisahDate = $annotation_timestamp['dateSeparator'] ?? ' ';
        }
        $dateFormat = date('d M Y', $strtotime).$pemisahDate.date('H:i:s', $strtotime);

        // Simpan gambar dengan timestamp
        $outputPath = '/tmp/ttd_with_timestamp'.basename($signature_path).$dateFormat.'.png';
        if ($request->input('refresh') == 1 && file_exists($outputPath)) {
            // dd(1,$outputPath,unlink($outputPath));
            $unlink = unlink($outputPath);
            log::info('getSignatureWithTimeStampKanan refresh:: unlink('.$outputPath.')'.$unlink);
        } elseif (file_exists($outputPath) && empty($request->debug == 1)) {
            return $outputPath;
        }

        try {
            // Muat gambar tanda tangan asli
            $signatureImage = self::loadImage($signature_path);
        } catch (\Exception $e) {
            exit('Error: '.$e->getMessage());
            log::Error('signatureImage load::'.$e->getMessage());
        }

        // Dapatkan dimensi gambar asli
        // dd($signature_path,$signatureImage);
        $originalWidth = imagesx($signatureImage);
        $originalHeight = imagesy($signatureImage);
        // dd(
        //     $originalWidth,$originalHeight
        // ,$signature_path,$signatureImage
        // ,getBoxSize([78.75,444,228.75,566.25]) , getBoxSize([105,301,305,464]) );

        // PERBAIKAN: Buat canvas baru dengan lebar diperluas untuk teks
        $canvasWidth = $originalWidth * 2; // Dobel lebar untuk ruang teks
        $canvasHeight = $originalHeight * 1;
        $canvas = imagecreatetruecolor($canvasWidth, $canvasHeight);

        // Set background transparan
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
        imagefill($canvas, 0, 0, $transparent);
        imagealphablending($canvas, true);

        // Copy gambar signature ke canvas (posisi kiri)
        imagecopy($canvas, $signatureImage, 0, 0, 0, 0, $originalWidth, $originalHeight);

        // Konversi tanda tangan ke warna yang diinginkan
        $annotation_sign = LibraryClayController::getSettingByCategory('annotation_sign');
        $hex = $annotation_sign['color'] ?? '#000000';
        [$r, $g, $b] = sscanf($hex, '#%02x%02x%02x');
        imagefilter($canvas, IMG_FILTER_COLORIZE, $r, $g, $b);

        // Tentukan warna teks (hitam)
        $textColor = imagecolorallocate($canvas, 0, 0, 0);

        // PERBAIKAN: Font size yang lebih besar dan perhitungan yang benar
        $fontSize = max(12, ($originalWidth * 5) / 100); // Minimal 12px
        $fontSize2 = max(14, ($originalWidth * 7) / 100); // Minimal 14px
        // dd($fontSize,$fontSize2);
        // Path font
        $fontPath = storage_path('/fonts/'.config('AnnotationConfig.main.font', 'arial.ttf'));

        // Cek apakah font file ada
        $useBuiltInFont = ! file_exists($fontPath);

        // PERBAIKAN: Posisi untuk timestamp dan nama (di sebelah kanan signature)
        $rightSectionX = $originalWidth + 10; // 10px margin dari signature
        $maxTextWidth = $originalWidth - 20; // Lebar area teks

        // PERBAIKAN: Posisi timestamp yang tidak terpotong
        $timestampY = $fontSize + 10; // Sesuaikan dengan ukuran font

        if ($useBuiltInFont) {
            // dd(1);
            // Gunakan font built-in GD jika TTF tidak tersedia
            $fontSizeBuiltIn = 5; // Font size maksimal (1-5)
            $fontSizeBuiltIn2 = 5;

            // Tambahkan timestamp ke canvas
            imagestring($canvas, $fontSizeBuiltIn, $rightSectionX, $timestampY - $fontSize, $dateFormat, $textColor);

            // Tulis nama di bawah timestamp
            $nameY = $timestampY + 25;
            imagestring($canvas, $fontSizeBuiltIn2, $rightSectionX, $nameY, $name, $textColor);

        } else {
            // dd(2);
            // Gunakan TTF font
            // Wrap text untuk timestamp jika terlalu panjang
            $timestampLines = self::wrapText($fontSize, 0, $fontPath, $dateFormat, $maxTextWidth);

            // Tambahkan timestamp ke canvas per baris
            foreach ($timestampLines as $i => $line) {
                $lineY = $timestampY + ($i * ($fontSize + 8));
                imagettftext($canvas, $fontSize, 0, $rightSectionX, $lineY, $textColor, $fontPath, $line);
            }

            // Posisi untuk nama (di bawah timestamp)
            $nameY = $timestampY + (count($timestampLines) * ($fontSize + 8)) + 20;
            $nameLines = self::wrapText($fontSize2, 0, $fontPath, $name, $maxTextWidth);

            // Tulis nama per baris
            foreach ($nameLines as $i => $line) {
                $lineY = $nameY + ($i * ($fontSize2 + 8));
                // Pastikan teks tidak keluar dari canvas
                if ($lineY < $canvasHeight - 20) {
                    imagettftext($canvas, $fontSize2, 0, $rightSectionX, $lineY, $textColor, $fontPath, $line);
                }
            }
        }

        // Debug: Uncomment untuk melihat area canvas
        if ($request->debug == 1) {
            $red = imagecolorallocate($canvas, 255, 0, 0);
            imagerectangle($canvas, 0, 0, $canvasWidth - 1, $canvasHeight - 1, $red);
            imagerectangle($canvas, $rightSectionX - 2, $timestampY - $fontSize - 2, $rightSectionX + $maxTextWidth + 2, $canvasHeight - 20, $red);
        }

        // Simpan hasil ke file
        imagepng($canvas, $outputPath);

        // Hapus resource gambar dari memori
        imagedestroy($signatureImage);
        imagedestroy($canvas);

        return $outputPath;
    }

    public function getSignatureWithTimeStampOLD($signature_path, $request)
    {
        // dd(pathinfo($signature_path));
        $token = $request->token;
        $user = $this->getImageTokenUser($token);
        $name = $user->name;
        // dd( $token,$name);
        // Cek apakah file tanda tangan ada
        if (! file_exists($signature_path)) {
            // Jika file tidak ditemukan
            abort(403, 'Signature file not found.');
        }

        // $signature_path = storage_path($signature->field_value);
        // Lokasi gambar tanda tangan
        $imagePath = $signature_path;

        // dd(pathinfo($signature_path));
        // Ambil waktu saat ini
        $currentTime = $request->currentTime ?? date('Y-m-d H:i:s');
        $strtotime = strtotime(base64_decode($currentTime));
        $dateFormat = date('d M Y H:i:s', $strtotime);
        // Simpan gambar dengan timestamp
        $outputPath = '/tmp/ttd_with_timestamp'.basename($signature_path).$dateFormat.'.png';
        if (file_exists($outputPath)) {
            return $outputPath;
        }

        // Muat gambar tanda tangan dengan transparansi
        // $image = imagecreatefrompng($imagePath);
        try {
            $image = self::loadImage($imagePath); // Memuat gambar dengan deteksi otomatis
        } catch (\Exception $e) {
            exit('Error: '.$e->getMessage());
        }

        // Konversi tanda tangan ke warna biru
        $annotation_sign = LibraryClayController::getSettingByCategory('annotation_sign');
        $hex = $annotation_sign['color'] ?? '#000000'; // fallback kalau null
        [$r, $g, $b] = sscanf($hex, '#%02x%02x%02x');
        imagefilter($image, IMG_FILTER_COLORIZE, $r, $g, $b);

        // Aktifkan mode alpha untuk transparansi
        imagealphablending($image, true);
        imagesavealpha($image, true);

        // Tentukan warna teks (hitam)
        $textColor = imagecolorallocate($image, 0, 0, 0);
        // $textColor = imagecolorallocate($image, 255, 255, 255);

        // Tentukan font (gunakan font default atau path ke file font .ttf)
        $fontSize = 5 / 100 * (imagesx($image)); // Font default GD (ukuran kecil)
        $fontSize2 = 7 / 100 * (imagesx($image)); // Font default GD (ukuran kecil)
        // Jika ingin menggunakan font custom, contoh:
        $fontPath = storage_path('/fonts/'.config('AnnotationConfig.main.font', 'arial.ttf'));

        // Tentukan posisi teks (x, y)
        $x = 10; // Jarak dari kiri
        $y = 10 + $fontSize; // Jarak dari bawah
        $y2 = imagesy($image) - 100; // Jarak dari bawah

        // Tambahkan teks timestamp ke gambar
        imagettftext($image, $fontSize, 0, $x, $y, $textColor, $fontPath, $dateFormat);
        // imagettftext($image, $fontSize2, 0, $x, $y2, $textColor, $fontPath, $name);
        // imagestring($image, $fontSize, $x, $y, $currentTime, $textColor);

        // Hitung posisi Y awal
        $yStart = imagesy($image) - 100;
        $maxWidth = imagesx($image) - 20;
        $lines = self::wrapText($fontSize2, 0, $fontPath, $name, $maxWidth);

        // Tulis teks per baris
        foreach ($lines as $i => $line) {
            imagettftext($image, $fontSize2, 0, 10, $yStart + ($i * ($fontSize2 + 5)), $textColor, $fontPath, $line);
        }

        imagepng($image, $outputPath);

        // return response()->file($outputPath, [
        //     'Content-Type' => 'image/png'
        // ]);

        // Tampilkan gambar ke browser
        // imagepng($image);
        // Hapus resource gambar dari memori
        imagedestroy($image);

        return $outputPath;
        // echo "Gambar tanda tangan dengan timestamp telah disimpan di: $outputPath";
    }

    public function getParafWithTimeStampKanan($paraf_path, $request)
    {
        $token = $request->token;
        $user = $this->getImageTokenUser($token);
        $name = $user->name;

        // Cek apakah file tanda tangan ada
        if (! file_exists($paraf_path)) {
            abort(403, 'Paraf file not found.');
        }

        // Ambil waktu saat ini
        $currentTime = $request->currentTime ?? date('Y-m-d H:i:s');
        $strtotime = strtotime(base64_decode($currentTime));
        $dateFormat = date('d M Y H:i:s', $strtotime);

        // Simpan gambar dengan timestamp
        $outputPath = '/tmp/ttd_with_timestamp'.basename($paraf_path).$dateFormat.'.png';

        if (file_exists($outputPath)) {
            return $outputPath;
        }

        try {
            // Muat gambar paraf asli
            $parafImage = self::loadImage($paraf_path);
        } catch (\Exception $e) {
            exit('Error: '.$e->getMessage());
        }

        // Dapatkan dimensi gambar asli
        $originalWidth = imagesx($parafImage);
        $originalHeight = imagesy($parafImage);

        // Buat canvas baru dengan lebar diperluas untuk menampung teks
        $canvasWidth = $originalWidth * 2; // Dobel lebar untuk memberikan ruang teks
        $canvasHeight = $originalHeight;
        $canvas = imagecreatetruecolor($canvasWidth, $canvasHeight);

        // Set background transparan
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
        imagefill($canvas, 0, 0, $transparent);
        imagealphablending($canvas, true);

        // Copy gambar paraf ke canvas (posisi kiri)
        imagecopy($canvas, $parafImage, 0, 0, 0, 0, $originalWidth, $originalHeight);

        // Konversi paraf ke warna yang diinginkan
        $annotation_sign = LibraryClayController::getSettingByCategory('annotation_sign');
        $hex = $annotation_sign['color'] ?? '#000000';
        [$r, $g, $b] = sscanf($hex, '#%02x%02x%02x');
        imagefilter($canvas, IMG_FILTER_COLORIZE, $r, $g, $b);

        // Tentukan warna teks (hitam)
        $textColor = imagecolorallocate($canvas, 0, 0, 0);

        // Tentukan ukuran font - perbaiki perhitungan
        $fontSize = max(12, ($originalWidth * 6) / 100); // Minimal 12px, lebih besar
        $fontSize2 = max(14, ($originalWidth * 6) / 100); // Minimal 14px, lebih besar

        // Path font - cek apakah font ada
        $fontPath = storage_path('/fonts/'.config('AnnotationConfig.main.font', 'arial.ttf'));

        // Jika font tidak ada, gunakan font built-in
        $useBuiltInFont = ! file_exists($fontPath);

        // Posisi untuk timestamp dan nama (di sebelah kanan paraf)
        $rightSectionX = $originalWidth + 10; // 10px margin dari paraf
        $maxTextWidth = $originalWidth - 20; // Lebar area teks

        // Posisi timestamp - perbaiki agar tidak terpotong
        $timestampY = $fontSize + 10; // Sesuaikan dengan ukuran font + margin

        if ($useBuiltInFont) {
            // Gunakan font built-in GD - ukuran 1-5
            $fontSizeBuiltIn = 5; // Font size maksimal untuk built-in font
            $fontSizeBuiltIn2 = 5; // Font size maksimal untuk built-in font

            // Tambahkan timestamp ke canvas
            imagestring($canvas, $fontSizeBuiltIn, $rightSectionX, $timestampY - $fontSize, $dateFormat, $textColor);

            // Tulis nama di bawah timestamp
            $nameY = $timestampY + 25; // Lebih jauh dari timestamp
            imagestring($canvas, $fontSizeBuiltIn2, $rightSectionX, $nameY, $name, $textColor);

        } else {
            // Gunakan TTF font
            // Debug: cek nilai fontSize
            // error_log("Font sizes: $fontSize, $fontSize2");

            // Wrap text untuk timestamp jika terlalu panjang
            $timestampLines = self::wrapText($fontSize, 0, $fontPath, $dateFormat, $maxTextWidth);

            // Tambahkan timestamp ke canvas per baris
            foreach ($timestampLines as $i => $line) {
                $lineY = $timestampY + ($i * ($fontSize + 8)); // Tambah spacing antar baris
                imagettftext($canvas, $fontSize, 0, $rightSectionX, $lineY, $textColor, $fontPath, $line);
            }

            // Posisi untuk nama (di bawah timestamp)
            $nameY = $timestampY + (count($timestampLines) * ($fontSize + 8)) + 20; // Lebih besar gap
            $nameLines = self::wrapText($fontSize2, 0, $fontPath, $name, $maxTextWidth);

            // Tulis nama per baris
            foreach ($nameLines as $i => $line) {
                $lineY = $nameY + ($i * ($fontSize2 + 8)); // Tambah spacing antar baris
                // Pastikan teks tidak keluar dari canvas
                if ($lineY < $canvasHeight - 20) { // Beri margin lebih besar dari bawah
                    imagettftext($canvas, $fontSize2, 0, $rightSectionX, $lineY, $textColor, $fontPath, $line);
                }
            }
        }

        // Debug: Tambahkan border merah untuk melihat area canvas (opsional)
        // $red = imagecolorallocate($canvas, 255, 0, 0);
        // imagerectangle($canvas, 0, 0, $canvasWidth-1, $canvasHeight-1, $red);

        // Simpan hasil ke file
        imagepng($canvas, $outputPath);

        // Hapus resource gambar dari memori
        imagedestroy($parafImage);
        imagedestroy($canvas);

        return $outputPath;
    }

    public function getParafStampSize($paraf_path, $request)
    {
        $token = $request->token;
        $user = $this->getImageTokenUser($token);
        $name = $user->name;

        if (! file_exists($paraf_path)) {
            abort(403, 'Signature file not found.');
        }

        $currentTime = $request->currentTime ?? date('Y-m-d H:i:s');
        $strtotime = strtotime(base64_decode($currentTime));
        $dateFormat = date('d M Y H:i:s', $strtotime);

        // Tambahkan suffix _resized50 agar tidak konflik dengan file asli
        $outputPath = '/tmp/ttd_resized_'.$request->input('reSize').basename($paraf_path).'.png';

        if ($request->input('refresh') == 1 && file_exists($outputPath)) {
            unlink($outputPath);
        } elseif (file_exists($outputPath) && empty($request->debug == 1)) {
            return $outputPath;
        }

        try {
            $sourceImage = self::loadImage($paraf_path);
        } catch (\Exception $e) {
            exit('Error: '.$e->getMessage());
        }

        // --- LOGIKA NORMALISASI SCALE ---
        // Ambil input, default ke 50 (0.5) jika kosong
        $rawResize = $request->input('reSize', 50);

        // Jika input dalam format persen (contoh: 80), konversi ke desimal (0.8)
        if ($rawResize > 1) {
            $scale = $rawResize / 100;
        } else {
            $scale = $rawResize;
        }

        // Jika hasil scale masih lebih dari 100% (1.0), set ke 0.25 (25%)
        if ($scale > 1) {
            $scale = 0.25;
        }

        // Pastikan scale tidak nol untuk menghindari error division by zero
        $scale = ($scale <= 0) ? 0.5 : $scale;

        $origW = imagesx($sourceImage);
        $origH = imagesy($sourceImage);
        $newW = $origW * $scale;
        $newH = $origH * $scale;

        // Buat canvas baru untuk hasil resize
        $image = imagecreatetruecolor($newW, $newH);

        // Pertahankan transparansi pada canvas baru
        imagealphablending($image, false);
        imagesavealpha($image, true);
        $transparent = imagecolorallocatealpha($image, 255, 255, 255, 127);
        imagefill($image, 0, 0, $transparent);

        // Proses Resize
        imagecopyresampled($image, $sourceImage, 0, 0, 0, 0, $newW, $newH, $origW, $origH);
        imagedestroy($sourceImage); // Hapus source asli dari memori
        // -------------------------

        // Konversi warna paraf (Biru/Custom)
        $annotation_sign = LibraryClayController::getSettingByCategory('annotation_sign');
        $hex = $annotation_sign['color'] ?? '#000000';
        [$r, $g, $b] = sscanf($hex, '#%02x%02x%02x');
        imagefilter($image, IMG_FILTER_COLORIZE, $r, $g, $b);

        imagealphablending($image, true);
        $textColor = imagecolorallocate($image, 0, 0, 0);
        $fontPath = storage_path('/fonts/'.config('AnnotationConfig.main.font', 'arial.ttf'));

        // Ukuran Font relatif terhadap gambar yang sudah di-resize
        $fontSize = 5 / 100 * $newW;
        $fontSize2 = 7 / 100 * $newW;

        // --- LOGIKA CENTER TEXT ---
        if ($request->currentTime) {
            // 1. Teks Tanggal (Atas Tengah)
            $bboxDate = imagettfbbox($fontSize, 0, $fontPath, $dateFormat);
            $textWidthDate = $bboxDate[2] - $bboxDate[0];
            $xDate = ($newW - $textWidthDate) / 2;
            $yDate = $fontSize + 10; // Margin atas
            imagettftext($image, $fontSize, 0, $xDate, $yDate, $textColor, $fontPath, $dateFormat);
        }

        if ($request->currentName) {
            // 2. Teks Nama (Bawah Tengah)
            $maxWidth = $newW - 20;
            $lines = self::wrapText($fontSize2, 0, $fontPath, $name, $maxWidth);

            // Hitung total tinggi blok teks untuk menentukan titik mulai (agar center secara vertikal di area bawah)
            $lineHeight = $fontSize2 + 5;
            $totalTextHeight = count($lines) * $lineHeight;
            $yStart = $newH - $totalTextHeight - 10; // 10px dari bawah

            foreach ($lines as $i => $line) {
                $bboxLine = imagettfbbox($fontSize2, 0, $fontPath, $line);
                $lineWidth = $bboxLine[2] - $bboxLine[0];
                $xLine = ($newW - $lineWidth) / 2; // Center horizontal per baris
                imagettftext($image, $fontSize2, 0, $xLine, $yStart + ($i * $lineHeight), $textColor, $fontPath, $line);
            }
        }

        imagepng($image, $outputPath);
        imagedestroy($image);

        return $outputPath;
    }

    public function getParafWithTimeStamp($paraf_path, $request)
    {
        // dd(pathinfo($paraf_path));
        $token = $request->token;
        $user = $this->getImageTokenUser($token);
        $name = $user->name;
        // dd( $token,$name);
        // Cek apakah file tanda tangan ada
        if (! file_exists($paraf_path)) {
            // Jika file tidak ditemukan
            abort(403, 'Signature file not found.');
        }

        // $paraf_path = storage_path($signature->field_value);
        // Lokasi gambar tanda tangan
        $imagePath = $paraf_path;

        // dd(pathinfo($paraf_path));
        // Ambil waktu saat ini
        $currentTime = $request->currentTime ?? date('Y-m-d H:i:s');
        $strtotime = strtotime(base64_decode($currentTime));
        $dateFormat = date('d M Y H:i:s', $strtotime);
        // Simpan gambar dengan timestamp
        $outputPath = '/tmp/ttd_with_timestamp'.basename($paraf_path).$dateFormat.'.png';
        if ($request->input('refresh') == 1 && file_exists($outputPath)) {
            // dd(1,$outputPath,unlink($outputPath));
            $unlink = unlink($outputPath);
            log::info('getSignatureWithTimeStampKanan refresh:: unlink('.$outputPath.')'.$unlink);
        } elseif (file_exists($outputPath) && empty($request->debug == 1)) {
            return $outputPath;
        }

        // Muat gambar paraf dengan transparansi
        // $image = imagecreatefrompng($imagePath);
        try {
            $image = self::loadImage($imagePath); // Memuat gambar dengan deteksi otomatis
        } catch (\Exception $e) {
            exit('Error: '.$e->getMessage());
        }
        // Konversi paraf ke warna biru
        $annotation_sign = LibraryClayController::getSettingByCategory('annotation_sign');
        $hex = $annotation_sign['color'] ?? '#000000'; // fallback kalau null
        [$r, $g, $b] = sscanf($hex, '#%02x%02x%02x');
        imagefilter($image, IMG_FILTER_COLORIZE, $r, $g, $b);
        // imagefilter($image, IMG_FILTER_COLORIZE, 0, 0, 255);

        // Aktifkan mode alpha untuk transparansi
        imagealphablending($image, true);
        imagesavealpha($image, true);

        // Tentukan warna teks (hitam)
        $textColor = imagecolorallocate($image, 0, 0, 0);
        // $textColor = imagecolorallocate($image, 255, 255, 255);

        // Tentukan font (gunakan font default atau path ke file font .ttf)
        $fontSize = 5 / 100 * (imagesx($image)); // Font default GD (ukuran kecil)
        $fontSize2 = 7 / 100 * (imagesx($image)); // Font default GD (ukuran kecil)
        // Jika ingin menggunakan font custom, contoh:
        $fontPath = storage_path('/fonts/'.config('AnnotationConfig.main.font', 'arial.ttf'));

        // Tentukan posisi teks (x, y)
        $x = 10; // Jarak dari kiri
        $y = 10 + $fontSize; // Jarak dari bawah
        $y2 = imagesy($image) - 100; // Jarak dari bawah

        // Tambahkan teks timestamp ke gambar
        imagettftext($image, $fontSize, 0, $x, $y, $textColor, $fontPath, $dateFormat);
        // imagettftext($image, $fontSize2, 0, $x, $y2, $textColor, $fontPath, $name);
        // imagestring($image, $fontSize, $x, $y, $currentTime, $textColor);

        // Hitung posisi Y awal
        $yStart = imagesy($image) - 100;
        $maxWidth = imagesx($image) - 20;

        $lines = self::wrapText($fontSize2, 0, $fontPath, $name, $maxWidth);

        // Tulis teks per baris
        foreach ($lines as $i => $line) {
            imagettftext($image, $fontSize2, 0, 10, $yStart + ($i * ($fontSize2 + 5)), $textColor, $fontPath, $line);
        }

        imagepng($image, $outputPath);

        // return response()->file($outputPath, [
        //     'Content-Type' => 'image/png'
        // ]);

        // Tampilkan gambar ke browser
        // imagepng($image);
        // Hapus resource gambar dari memori
        imagedestroy($image);

        return $outputPath;
        // echo "Gambar tanda tangan dengan timestamp telah disimpan di: $outputPath";
    }

    public function getSignatureWithTimeStampKananKekecilan($signature_path, $request)
    {
        $token = $request->token;
        $user = $this->getImageTokenUser($token);
        $name = $user->name;

        if (! file_exists($signature_path)) {
            abort(403, 'Signature file not found.');
        }

        // Ambil waktu saat ini
        $currentTime = $request->currentTime ?? date('Y-m-d H:i:s');
        $strtotime = strtotime(base64_decode($currentTime));
        $dateFormat = date('Y.m.d H:i:s', $strtotime);

        // Lokasi penyimpanan gambar hasil
        $outputPath = '/tmp/ttd_with_timestamp_'.basename($signature_path).$dateFormat.'.png';
        if (file_exists($outputPath)) {
            return $outputPath;
        }

        // Muat gambar tanda tangan dengan transparansi
        $signature = imagecreatefrompng($signature_path);
        $signatureWidth = imagesx($signature);
        $signatureHeight = imagesy($signature);

        // Tentukan font dan ukuran dinamis
        $fontPath = storage_path('/fonts/arial.ttf');
        $fontSize = $signatureHeight * 0.3; // 30% dari tinggi tanda tangan
        $dateFontSize = $fontSize * 0.8; // Ukuran tanggal lebih kecil

        // Hitung panjang teks
        $textBox = imagettfbbox($fontSize, 0, $fontPath, $name);
        $textWidth = abs($textBox[4] - $textBox[0]); // Lebar teks nama
        $dateBox = imagettfbbox($dateFontSize, 0, $fontPath, $dateFormat);
        $dateWidth = abs($dateBox[4] - $dateBox[0]); // Lebar teks tanggal

        // Tentukan lebar area teks minimal
        $textAreaWidth = max($textWidth, $dateWidth) + 20; // Tambah padding 20px

        // Buat canvas baru yang cukup lebar
        $newWidth = $signatureWidth + $textAreaWidth;
        $newHeight = $signatureHeight;
        $image = imagecreatetruecolor($newWidth, $newHeight);

        // Atur transparansi
        imagesavealpha($image, true);
        $transparent = imagecolorallocatealpha($image, 0, 0, 0, 127);
        imagefill($image, 0, 0, $transparent);

        // Salin tanda tangan ke kiri canvas baru
        imagecopy($image, $signature, 0, 0, 0, 0, $signatureWidth, $signatureHeight);

        // Tentukan warna teks
        $textColor = imagecolorallocate($image, 0, 0, 255); // Biru

        // Hitung posisi teks agar sejajar dengan tanda tangan
        $textX = $signatureWidth + 10; // Beri jarak 10px dari tanda tangan
        $textY = ($newHeight / 2) - ($fontSize / 3);

        // Tulis nama
        imagettftext($image, $fontSize, 0, $textX, $textY, $textColor, $fontPath, $name);

        // Tulis tanggal di bawah nama
        imagettftext($image, $dateFontSize, 0, $textX, $textY + ($fontSize * 1.2), $textColor, $fontPath, $dateFormat);

        // Simpan gambar hasil
        imagepng($image, $outputPath);

        // Hapus resource gambar dari memori
        imagedestroy($image);
        imagedestroy($signature);

        return $outputPath;
    }

    // funngsi ambil paraf
    /**
     * User pemilik gambar getSignature / getParaf. Token launch memakai resolveImageUser() (tidak kedaluwarsa,
     * lihat AnnotationLaunchTokenService); token lama sama seperti getTokenIdOrEmail().
     */
    public function getImageTokenUser($token = null)
    {
        $launchTokens = app(AnnotationLaunchTokenService::class);
        if ($launchTokens->isLaunchToken($token)) {
            return $launchTokens->resolveImageUser($token) ?? abort(401, 'Unauthorized');
        }

        return $this->getTokenIdOrEmail($token);
    }

    /**
     * Nilai user_details = rujukan gambar di Master Data (bucket app03, rancangan gambar user 2026-11-18), mis.
     * "app03:signature" atau "app03:signature/<nama>.png"; bukan path file lokal.
     */
    public static function isUserMediaRef(?string $value): bool
    {
        return is_string($value) && preg_match('/^app03[a-z0-9-]*:/i', trim($value)) === 1;
    }

    /**
     * Path cache lokal gambar Master Data lewat UserMediaResolver (paket bangsamu/sso). Gambar tidak ada = 403 seperti file
     * lokal hilang; client belum terpasang / Master Data tidak terjangkau tanpa cache = 503 (coba lagi, bukan "tidak punya").
     */
    protected static function userMediaPath(string $type, ?string $email, string $notFound): string
    {
        if (! $email) {
            abort(403, $notFound);
        }
        if (! app()->bound(UserMediaResolver::class)) {
            abort(503, 'Gambar Master Data belum bisa dibaca: client gambar user (bangsamu/sso) belum terpasang.');
        }
        try {
            $path = app(UserMediaResolver::class)->localPath($type, $email);
        } catch (\Throwable $e) {
            Log::warning('[ApiAnnotationController] gambar Master Data '.$type.' '.$email.' gagal dibaca: '.$e->getMessage());
            abort(503, 'Gambar Master Data sedang tidak bisa diambil, coba lagi.');
        }
        if (! $path || ! is_file($path)) {
            abort(403, $notFound);
        }

        return $path;
    }

    public function getParaf(Request $request)
    {
        $token = $request->token;
        $user = $this->getImageTokenUser($token);
        $user_id = $user->id ?? 0;
        $user_email = $user->email ?? null;

        if (! SchemaColumns::hasTable('user_details')) {
            $paraf = null;
        } else {
            $paraf_query = UserDetail::select('field_value')->where('field_key', 'paraf')
                ->where(function ($query) use ($user_id, $user_email) {
                    $query->where('user_id', $user_id);
                    if ($user_email) {
                        $query->orWhere('user_email', $user_email);
                    }
                })->orderBy('id', 'desc');
            $paraf = $paraf_query->first();
        }

        Log::info('[ApiAnnotationController.getParaf] ', [
            'request' => $request->all(),
            'paraf' => $paraf?->toArray() ?? null,
        ]);

        if ($paraf) {
            // Bug fix: path di DB sudah ada /media, disk media root-nya sudah di storage/media
            $cleaned_path = str_replace('/media', '', ($paraf?->field_value ?? ''));

            if (self::isUserMediaRef($paraf->field_value)) {
                $paraf_path = self::userMediaPath('paraf', $user_email, 'Paraf file not found.');
            } elseif (Storage::disk('media')->exists($cleaned_path)) {
                $paraf_path = Storage::disk('media')->path($cleaned_path);
            } elseif (file_exists(storage_path($paraf->field_value))) {
                $paraf_path = storage_path($paraf->field_value);
            } elseif (Storage::disk('media')->exists($paraf->field_value)) {
                $paraf_path = Storage::disk('media')->path($paraf->field_value);
            } else {
                abort(403, 'Paraf file not found.');
            }

            if ($request->currentTime) {
                if ($request->position == 'right') {
                    $paraf_path = self::getParafWithTimeStampKanan($paraf_path, $request);
                } elseif ($request->reSize) {
                    $paraf_path = self::getParafStampSize($paraf_path, $request);
                } else {
                    $paraf_path = self::getParafWithTimeStamp($paraf_path, $request);
                }
            }
            if ($request->reSize) {
                $paraf_path = self::getParafStampSize($paraf_path, $request);
            }

            return response()->file($paraf_path, [
                'Content-Type' => 'image/png',
            ]);
        } else {
            abort(403, 'No paraf found for the user.');
        }
    }

    public function getSignature(Request $request)
    {
        $token = $request->token;
        $user = $this->getImageTokenUser($token);
        $user_id = $user->id ?? 0;
        $user_email = $user->email ?? null;
        $signature_query = null;

        if (! SchemaColumns::hasTable('user_details')) {
            // Handle jika tabel tidak ditemukan (misal: return default atau log error)
            $signature = null;
            $message_error = 'tabel user_details tidak ditemukan';

        } else {
            // sama dengan getParaf: email kosong jangan ikut di-OR (user_email = 0 di MySQL cocok ke semua email)
            $signature_query = UserDetail::select('field_value')->where('field_key', 'signature')
                ->where(function ($query) use ($user_id, $user_email) {
                    $query->where('user_id', $user_id);
                    if ($user_email) {
                        $query->orWhere('user_email', $user_email);
                    }
                })->orderBy('id', 'desc');
            $signature = $signature_query->first();
            // ->where('user_id', $user_id)->orWhere('user_email', $user_email)->orderBy('id', 'desc')->first();
            // dd($signature->toRawSql(),$user->toArray(),$user_email,$token, $user_id, $signature);
        }
        Log::info('[ApiAnnotationController.getSignature] ', [
            'request' => $request->all(),
            'signature' => $signature?->toArray() ?? null,
            'query' => $signature_query?->toRawSql() ?? null,
        ]);

        if ($signature) {
            // sama dengan getParaf: path di DB bisa diawali /media (root disk media), path storage lama, atau path mentah
            $cleaned_path = str_replace('/media', '', ($signature->field_value ?? ''));
            Log::info('[ApiAnnotationController.getSignature validate path signature]', [
                'signature->field_value' => $signature->field_value,
                // rujukan Master Data (app03:) tidak ada di disk media; app tanpa disk media juga tidak boleh 500 di sini
                'file_exists' => self::isUserMediaRef($signature->field_value) ? null : Storage::disk('media')->exists($cleaned_path),
            ]);

            if (self::isUserMediaRef($signature->field_value)) {
                $signature_path = self::userMediaPath('signature', $user_email, 'Signature file not found.');
            } elseif (Storage::disk('media')->exists($cleaned_path)) {
                $signature_path = Storage::disk('media')->path($cleaned_path);
            } elseif (file_exists(storage_path($signature->field_value))) {
                $signature_path = storage_path($signature->field_value);
            } elseif (Storage::disk('media')->exists($signature->field_value)) {
                $signature_path = Storage::disk('media')->path($signature->field_value);
            } else {
                abort(403, 'Signature file not found.');
            }

            if ($request->currentTime) {
                if ($request->position == 'right') {
                    $signature_path = self::getSignatureWithTimeStampKanan($signature_path, $request);
                } else {
                    $signature_path = self::getSignatureWithTimeStamp($signature_path, $request);
                }
            }

            return response()->file($signature_path, [
                'Content-Type' => 'image/png',
            ]);
        }

        // Jika signature tidak ditemukan
        abort(403, $message_error ?? 'No signature found for the user.');
    }

    public function setAnnotationId(Request $request)
    {
        $annotation_id = $request->annotation_id;
        $file_name_input = $request->file_name;

        // Pastikan tidak null
        if (empty($file_name_input) || empty($annotation_id)) {
            Log::warning('[Webhook Receiver] Data tidak lengkap', [
                'annotation_id' => $annotation_id,
                'file_name' => $file_name_input,
            ]);

            return response()->json(['error' => 'annotation_id atau file_name kosong'], 400);
        }

        // Pastikan nama file berakhiran .pdf (case-insensitive)
        if (! preg_match('/\.pdf$/i', $file_name_input)) {
            $filename = $file_name_input.'.pdf';
            Log::info('[Webhook Receiver] Menambahkan ekstensi .pdf pada nama file', [
                'asli' => $file_name_input,
                'final' => $filename,
            ]);
        } else {
            $filename = $file_name_input;
        }

        // Log aktivitas sebelum update
        Log::info('[Webhook Receiver] Menerima request setAnnotationId', [
            'annotation_id' => $annotation_id,
            'filename' => $filename,
        ]);

        try {
            $updated = Gallery::where('filename', $filename)
                ->update(['annotation_id' => $annotation_id]);

            if ($updated) {
                Log::info('[Webhook Receiver] Berhasil update annotation_id', [
                    'filename' => $filename,
                    'annotation_id' => $annotation_id,
                ]);

                return response()->json(['message' => 'Annotation ID updated', 'updated' => $updated]);
            } else {
                Log::warning('[Webhook Receiver] File tidak ditemukan untuk update', [
                    'filename' => $filename,
                    'annotation_id' => $annotation_id,
                ]);

                return response()->json(['message' => 'File tidak ditemukan'], 404);
            }
        } catch (\Throwable $e) {
            Log::error('[Webhook Receiver] Gagal update annotation_id', [
                'filename' => $filename,
                'annotation_id' => $annotation_id,
                'error' => $e->getMessage(),
            ]);

            return response()->json(['error' => 'Terjadi kesalahan saat update'], 500);
        }
    }

    public function getRequisitionId(Request $request)
    {
        $annotation_id = $request->annotation_id;
        $filename = $request->file_name.'.pdf'; // 'Route-Slip_20000-SPB-BTN-GA-0010160.pdf'
        // dd($filename,$request->all());
        $Gallery = Gallery::where('filename', $filename)->first();

        // dd($Gallery,$Gallery->object_id);
        return $Gallery->object_id ?? null;
    }

    public function getRouting(Request $request)
    {
        $user_id = $request->user_id ?? 0;
        $email = $request->email ?? 0;
        $name = $request->name ?? 0;
        $file_name = $request->file_name ?? 0;
        $file_name_array = explode('Req-Slip_', $file_name);

        $getRequisitionId = self::getRequisitionId($request);
        $annotation_id = $request->annotation_id;

        $Requisition = Requisition::find($getRequisitionId);
        // dd($getRequisitionId,$request->all(),$Requisition->toArray(),$file_name,$file_name_array);
        $version = $Requisition->version ?? null;
        $requisition_number = @$file_name_array[1];

        $filename = $request->file_name.'.pdf'; // 'Route-Slip_20000-SPB-BTN-GA-0010160.pdf'
        $Routing = Routing::where('object_id', $getRequisitionId)
            // ->where('active', 1)
            // ->where('requisition_number', $requisition_number) ganti by requisition.id
            ->where('version', $version)
            ->where('status', 'open')
            ->where('label_email', $email)
            ->first();

        // dd($Routing,$email,@$Gallery->object_id,$filename);
        return $Routing;
    }

    public function getCurrentUser(Request $request)
    {
        $token = $request->token;
        if (empty($token)) {
            abort(401, 'Unauthorized');
        }
        $file_name = $request->file_name;
        $code_number = explode('_', $file_name);
        $permission = false;
        $signature_url = url('api/getSignature?token='.$token);
        $paraf_url = url('api/getParaf?token='.$token);
        // cek token id or email
        $user = $this->getTokenIdOrEmail($token);
        $launchTokens = app(AnnotationLaunchTokenService::class);

        $user_id = $user->id ?? 0;
        $email = $user->email ?? 0;
        $name = $user->name ?? 0;

        $request->merge([
            'user_id' => $user_id,
            'email' => $email,
            'name' => $name,
            'file_name' => $file_name,
        ]);

        /* ambil mnilai dari env HAVE_ROUTING jika true ada module routing */
        if (config('app.HAVE_ROUTING')) {
            $getRouting = self::getRouting($request);
            if ($getRouting) {
                $permission = $getRouting->active == 1 ? true : false;
            } else {
                $permission = false;
            }
        } else {
            $getRouting = null;
            $permission = true;
        }

        // dd($getRouting,config('app.HAVE_ROUTING'));

        // stamp per lingkup (opt-in, lihat docs/annotation-stamp.md); null = field `stamps` tidak dikirim
        $stamps = app(AnnotationStampService::class)->forViewer($request, $user, $permission);

        $value = true;
        // dd($permission,$code_number,$getRouting,$user);
        // $signature = UserDetail::select('field_value')->where('field_key','signature')->where('user_id',$user_id)->first();
        // if($signature){
        // $signature_url = storage_path($signature->field_value);
        // $file_signature = storage_path($user->signature ?? 'no-image.png');
        // }else{
        //     $signature_url = null;
        // }
        // dd($signature,Auth::user());
        if ($value) {
            $data = [
                // token launch sudah dicek session-nya di server, viewer tidak perlu cek cookie lintas-origin
                'validate_session' => $launchTokens->isLaunchToken($token) && $launchTokens->checksSession()
                    ? false
                    : config('AnnotationConfig.main.VALIDATE_SESSION'),
                'success' => true,
                'user' => [
                    'id' => $user_id,
                    'user' => $email,
                    'name' => $name,
                    'permission' => $permission,
                    'routing_id' => @$getRouting->id,
                    // 'signature_url' => public_path() . 'img/signature/signature.png'
                    'signature_url' => $signature_url,
                    'paraf_url' => $paraf_url,
                ] + ($stamps === null ? [] : ['stamps' => $stamps]),
                'session' => [
                    'logged_in' => auth()->check(),
                    'user' => auth()->user(),
                ],
                // 'user' => [
                //     'id' => 2,
                //     'user' => "demo2@demo.com",
                //     'name' => "Demo2",
                //     'permission' => '',
                //     'signature_url' => 'https://w7.pngwing.com/pngs/514/114/png-transparent-file-signature-signature-miscellaneous-angle-text-thumbnail.png'
                // ],
            ];
        } else {
            $data = [
                'success' => false,
            ];
        }

        return response()->json(
            $data, 200, [
                'Access-Control-Allow-Origin' => config('AnnotationConfig.main.URL'),
                'Access-Control-Allow-Credentials' => 'true',
            ]);
    }

    public function getUserSignatureStatus(Request $request)
    {
        $data = [
            'success' => true,
            'status' => true,
        ];

        return response()->json($data);
    }

    public function getStatusRouting(Request $request)
    {
        $data = [
            'status' => false,
        ];

        return response()->json($data);
    }

    public function getFilePath(Request $request)
    {
        $data = [
            'status' => true,
            // 'file' => public_path() . "/document/pdf/7757-21323-SPB-TCC-IT-000001.pdf"
            // 'file' => "https://pdfobject.com/pdf/sample.pdf"
        ];

        return response()->json($data);
    }

    public function checkMapRoutingTo(Request $request)
    {
        $data = [
            'success' => true,
            'rout' => [
                'file' => public_path().'/document/pdf/7757-21323-SPB-TCC-IT-000001.pdf',
                // 'file' => "https://pdfobject.com/pdf/sample.pdf",
                'file_name' => '7757-21323-SPB-TCC-IT-000001.pdf',
                'indicate' => '9',
                'person' => 'azizi.haq@demo.com',
            ],

        ];

        return response()->json($data);
    }

    public function routing(Request $request)
    {
        $data = [
            0 => 'spb_corporate',
            'type_mod' => 'spb_corporate',
        ];

        return response()->json($data);
    }

    public function getPdfFile(Request $request)
    {
        // $file_url = $request->session()->previousUrl();

        // dd($file_url);

        // $path = public_path() . "/document/pdf/7757-21323-SPB-TCC-IT-000001.pdf";
        // DB::table('ma_file_manager')->find($request->file_id)->first();

        $path = '';

        // return response()->json($data);
        echo file_get_contents($path);
    }

    public function getAnnotations(Request $request)
    {
        $countShowAnnotation = DB::table('pdf_annotate')->where('status', 'Show')->count();
        $countHiddenAnnotation = DB::table('pdf_annotate')->where('status', 'Hidden')->count();

        $file_id = $request->file_id;
        $page = $request->page;

        $annotations_db = DB::table('pdf_annotate')
            // ->leftJoin('ts_org_person as tbl2', 'tbl1.person_id', 'tbl2.person_id')
            ->select(
                'annotate_id as id',
                'annotate_type as name',
                'annotate_title as username',
                'annotate_content as content',
                'annotate_rect as rect',
                'annotate_page as page',
                'person_id',
                // 'tbl2.person_name as title',
                'deg',
                'style',
                'status',
                'parent',
            )
            ->where('file_id', $file_id)
            ->where('annotate_page', $page)
            ->get()->toArray();
        // dd($annotations_db);
        $annotations = [];
        $reply_annotation = [];

        foreach ($annotations_db as $annotation) {
            if ($annotation->name == 'Reply') {
                $reply_annotation[] = $annotation;
            } else {
                $annotations[] = $annotation;
            }
        }

        foreach ($annotations as $key => $annotation) {
            if ($annotation->name == 'Comment') {
                foreach ($reply_annotation as $r_ann) {
                    if ($r_ann->parent == $annotation->id) {
                        $annotations[$key]->childern[] = $r_ann;
                    }
                }
            }
        }

        $countAnnotation = count($annotations_db);

        $data = [
            'success' => true,
            'totalAnnot' => $countAnnotation,
            'totalAnnotShow' => $countShowAnnotation,
            'totalAnnotHidden' => $countHiddenAnnotation,
            'annotations' => $annotations,
        ];

        return response()->json($data);
    }

    public function getUserProfile(Request $request)
    {
        $data = [
            'success' => true,
            'user' => [
                'user' => 'demo@demo.com',
                'name' => 'Demo',
            ],
        ];

        return response()->json($data);
    }

    // public function getPersonID(Request $request)
    // {
    //     $data = 'azizi.haq@demo.com';

    //     return response()->json($data);
    // }

    public function getUserLevel(Request $request)
    {
        $data = [
            'success' => true,
            'status' => true,
        ];

        return response()->json($data);
    }

    public function getCommentModificator(Request $request)
    {
        $data = [
            'commentModificator' => 'azizi.haq@demo.com',
            'modificatorName' => 'Azizi KH',
        ];

        return response()->json($data);
    }

    public function getUserSignature(Request $request)
    {
        $path = public_path().'/img/signature/signature.png';
        echo file_get_contents($path);
    }

    public function saveAnnotations(Request $request)
    {

        $r_annotations = $request->annotations;
        $fileId = $request->file_id;
        $routing = $request->routing;
        $username = $request->user;
        $debugStat = 1;
        // dd($r_annotations);
        $newAnnotations = @$r_annotations['new'] ?? [];
        $modifiedAnnotations = @$r_annotations['modified'] ?? [];
        $deletedAnnotations = @$r_annotations['deleted'] ?? [];
        // $hideAnnotations = $_POST['annotations']['hide'];
        // $unhideAnnotations = $_POST['annotations']['unhide'];

        if (! empty($newAnnotations)) {
            $insert = self::insertNewAnnotations($newAnnotations, $fileId, $username, $debugStat);
        }
        if (! empty($modifiedAnnotations)) {
            $update = self::updateModifiedAnnotations($modifiedAnnotations, $fileId, $username, $debugStat);
        }
        if (! empty($deletedAnnotations)) {
            $delete = self::deleteAnnotations($deletedAnnotations, $fileId, $routing, $username, $debugStat);
        }
        // $hide = hideAnnotations($hideAnnotations,$fileId,$routing,$dbLink,$debugStat);
        // $unhide = unhideAnnotations($unhideAnnotations,$fileId,$routing,$dbLink,$debugStat);

        $data = [
            'success' => true,
            'notif' => 'Saved',
            'message' => 'Annotations Updated & Saved Successfully',
            'annotations' => [
                'new' => @$insert ?? [],
                'modified' => @$update ?? [],
                'deleted' => @$delete ?? [],
                // "hide" => [
                //     "success" => false,
                //     "message" => "no affected annotation",
                // ],
                // "unhide" => [
                //     "success" => false,
                //     "message" => "no affected annotation",
                // ],
            ],
        ];

        return response()->json($data);
    }

    public function insertNewAnnotations($items, $fileId, $username, $debugStat)
    {
        if (! empty($items)) {

            $data = [];
            foreach ($items as $key => $item) {
                $parentAnnt = @$item['parent'];

                $style = json_encode(@$item['style']);

                if (! $style) {
                    $style = '';
                }

                $content = $item['content'];

                if ($item['hide'] == 'true') {
                    $displayStat = 'Hidden';
                } else {
                    $displayStat = 'Show';
                }

                $created_date = date('Y-m-d H:i:s');
                $rect = $item['rect'];
                $rect_real = $item['rect_real'];

                $data[$key] = [
                    'file_id' => $fileId,
                    'annotate_type' => $item['name'],
                    'annotate_title' => $username,
                    'annotate_content' => $content,
                    'annotate_rect' => '['.@$rect[0].','.@$rect[1].','.@$rect[2].','.@$rect[3].']',
                    'annotate_rect_real' => '['.@$rect_real[0].','.@$rect_real[1].','.@$rect_real[2].','.@$rect_real[3].']',
                    'annotate_page' => $item['page'],
                    'person_id' => $username,
                    'parent' => $parentAnnt,
                    'deg' => @$item['deg'] ?? 0,
                    'style' => $style,
                    'status' => $displayStat,
                    'created_date' => $created_date,
                ];

                // $getTypeMod = DB::table('ts_routing')->select('type_mod')->where('rout_id', $routing)->first();

                // $type_mod = $getTypeMod->type_mod;
                // if ($type_mod == "ap_invoices" || $type_mod == "draft_po") {
                //     $data[$key]['annot_type_mod'] = $type_mod;
                //     $data[$key]['annot_rout_id'] = $routing;
                // }
            }
            // $sql = substr($sql,0,-1);

            //  echo $sql;
            //  $query = $dbLink->prepare($sql);

            // if($query){
            // $debugging = printQuery($debugStat,$sql);
            $debugging = '';

            $insertStatus = DB::table('pdf_annotate')->insert($data);

            if ($insertStatus) {
                return [
                    'success' => true,
                    'message' => 'Saved',
                    'debug' => $debugging,
                ];
            } else {
                return [
                    'success' => false,
                    'error' => 3,
                    'message' => "Annotation Can't be Saved after Prepare",
                    'debug' => $debugging,
                ];
            }
            // }else{
            //     return (array(
            //     'success'=>false,
            //     "error"=>3,
            //     'message'=>"Annotation Can't be Saved"
            //     ];
            // }
        } else {
            $data = [
                'success' => true,
                'message' => 'no new annotation saved',
            ];

            return $data;
        }
    }

    public function updateModifiedAnnotations($items, $fileId, $username, $debugStat)
    {
        // dd($items, $fileId, $username, $debugStat);
        $affected = 0;
        $data = [];
        if (! empty($items)) {
            foreach ($items as $key => $item) {
                $style = json_encode(@$item['style']);

                if (! $style) {
                    $style = '';
                }

                if (@$item['hide'] == 'true') {
                    $displayStat = 'Hidden';
                } else {
                    $displayStat = 'Show';
                }

                $arrres = explode('<div', $item['content']);

                if (count($arrres) > 1) {
                    $arrres = $arrres[1];
                    $arrres = explode('red;padding:2px;">', $arrres);
                    if (count($arrres) > 1) {
                        $arrres = explode('</div', $arrres[1]);
                        $item['content'] = $arrres[0];
                    } else {
                        $item['content'] = $arrres[1];
                    }
                }
                $content = $item['content'];
                $rect = $item['rect'];
                $rect_real = @$item['rect_real'];
                // $updateStatus = DB::table('pdf_annotate')->update($data);

                $dataUpdate = [
                    'annotate_rect' => '['.@$rect[0].','.@$rect[1].','.@$rect[2].','.@$rect[3].']',
                    'annotate_rect_real' => '['.@$rect_real[0].','.@$rect_real[1].','.@$rect_real[2].','.@$rect_real[3].']',
                    'annotate_content' => $content,
                    'deg' => @$item['deg'] ?? 0,
                    'style' => $style,
                    'status' => $displayStat,
                ];

                $annotateUpdate = DB::table('pdf_annotate')
                    ->where('file_id', $fileId)
                    ->where('annotate_id', $item['id'])
                    ->update($dataUpdate);

                // echo $sql;
                // $query = $dbLink->prepare($sql);

                // if($query){
                // $debugging = printQuery($debugStat,$sql);
                //     $status = mysqli_query($dbLink,$sql);
                //     if($status){
                $affected++;
                //     }
                // }
            }
            $debugging = '';
            if ($affected > 0) {
                $data = [
                    'success' => true,
                    'message' => $affected.' annotations changed',
                    'debug' => $debugging,
                ];
            } else {
                $data = [
                    'success' => true,
                    'message' => 'no modified annotation',
                ];
            }
        } else {
            $data = [
                'success' => true,
                'message' => 'no modified annotation',
            ];
        }

        return $data;
    }

    public function deleteAnnotations($items, $fileId, $username, $debugStat)
    {
        $affected = 0;
        if (! empty($items)) {
            foreach ($items as $key => $item) {

                $deleteAnnotate = DB::table('pdf_annotate')
                    ->where('annotate_id', $item['id'])
                    ->orWhere('parent', $item['id'])
                    ->delete();
                // ->update(['status' => 'Hidden']); //soft deleted

                if ($deleteAnnotate) {
                    $affected++;
                }
            }
        }

        $debugging = '';
        if ($affected > 0) {
            // return true;
            return [
                'success' => true,
                'message' => $affected.' annotations deleted',
                'debug' => $debugging,
            ];
        } else {
            // return false;
            return [
                'success' => false,
                'message' => 'no deleted annotation',
            ];
        }
    }

    public function getAnnotationID(Request $request)
    {
        $annotation = $request->annotation;
        $file_id = $request->file_id;
        $rect = $annotation['rect'];
        $rect_real = $annotation['rect_real'];

        $content = $annotation['content'];

        $style = @$annotation['style'] ? json_encode($annotation['style']) : 'null';
        $parentAnnt = @$annotation['parent'] ? $annotation['parent'] : null;
        $displayStat = $annotation['hide'] == 'true' ? 'Hidden' : 'Show';

        $annotation = DB::table('pdf_annotate')
            ->select(
                'annotate_id'
            )
            ->where('file_id', $file_id)
            ->where('annotate_type', $annotation['name'])
            ->where('annotate_title', $annotation['person'])
            ->where('annotate_content', $content)
            ->where('annotate_rect', '['.@$rect[0].','.@$rect[1].','.@$rect[2].','.@$rect[3].']')
            ->where('annotate_rect_real', '['.@$rect_real[0].','.@$rect_real[1].','.@$rect_real[2].','.@$rect_real[3].']')
            ->where('annotate_page', $annotation['page'])
            ->where('person_id', $annotation['person'])
            ->where('parent', $parentAnnt)
            ->where('deg', @$annotation['deg'] ?? 0)
            ->where('style', $style)
            ->where('status', $displayStat)
            ->first();

        if ($annotation) {
            $data = [
                'status' => 'success',
                'ID' => $annotation->annotate_id,
            ];
        } else {
            $data = [
                'status' => 'failed',
                'error' => 'no matched ID found',
            ];
        }

        return response()->json($data);
    }

    public function countAnnotOnCurrentPage(Request $request)
    {
        if ($request->page && $request->fileId) {
            $annotation = DB::table('pdf_annotate')
                ->where('file_id', $request->fileId)
                ->where('annotate_page', $request->page)
                ->count();

            return $annotation;
        } else {
            return 'Not Found';
        }
    }

    public function getSignatureProperties(Request $request)
    {
        // $person = $request->person;

        // if ($person != null) {
        //     $signature = DB::table('ts_org_person')
        //         ->select(
        //             'person_no',
        //             'person_id',
        //             'person_name',
        //             'signature',
        //             'signature_ext',
        //         )
        //         ->where('person_id', $request->person)
        //         ->where('person_active', 1)
        //         ->first();

        //     if ($signature) {
        $imageData = file_get_contents('https://w7.pngwing.com/pngs/86/846/png-transparent-signature-signature-angle-text-monochrome-thumbnail.png');
        $image = imagecreatefromstring($imageData);
        $width = imagesx($image);
        $height = imagesy($image);

        return $width.'|||'.$height;
        //     }
        // } else {
        //     return "Oops something went wrong !!!";
        // }
    }

    public function downloadAnnotatedPdf(Request $request)
    {
        $file_id = @$request->file_id;
        $file_url = @$request->file_url;
        $pixel = @explode('x', $request->pixel);

        if (empty($file_id) && empty($file_url)) {
            return 'Wrong url parameter!';
        }

        if ($file_id) {
            $file = DB::table('ma_file_manager')
                ->select('*')
                ->where('id', $file_id)
                ->first();
        } elseif ($file_url) {
            $file = DB::table('ma_file_manager')
                ->select('*')
                ->where('file_url', $file_url)
                ->first();
        }

        if (empty($file)) {
            return 'File data not found!';
        }

        $file_id = $file->id;
        $file_name = $file->file_name;

        // Get Sub Folder Name
        $parsedUrl = parse_url($file->file_url);
        $host_url = $parsedUrl['host'] ?? '';
        $sub_folder = str_replace('.', '-', $host_url);

        $path_folder = storage_path('app/public/'.$sub_folder.'/');

        $source_file = $path_folder.$file_name.'-'.$file->id.'.pdf';
        $source_file_new = $path_folder.$file_name.'-'.$file->id.'-1.4.pdf';

        // self::checkPdfVersion($source_file, $source_file_new);

        $annotations = DB::table('pdf_annotate')
            // ->leftJoin('ts_org_person as tbl2', 'tbl1.person_id', 'tbl2.person_id')
            ->select(
                'annotate_id as id',
                'annotate_type as name',
                'annotate_title as username',
                'annotate_content as content',
                'annotate_rect as rect',
                'annotate_rect_real as rect_real',
                'annotate_page as page',
                'annotate_type as type',
                'person_id',
                // 'tbl2.person_name as title',
                'deg',
                'style',
                'status',
                'parent',
            )
            ->where('file_id', $file_id)
            ->where('status', 'Show')
            ->get();

        $engine = 'Fpdi';
        $method = 'annotatedPdf'.$engine;

        if (method_exists(__CLASS__, $method)) {
            return self::$method($file, $annotations, $path_folder, $pixel); // Call the method dynamically
        } else {
            return abort(403, "Method $method does not exist.");
        }
    }

    public function checkPdfVersion($source_file, $source_file_new)
    {
        if (! file_exists($source_file)) {
            abort(403, 'checkPdfVersion not found file::'.$source_file);
        }

        // read pdf file first line because pdf first line contains pdf version information
        $filepdf = fopen($source_file, 'r');
        if ($filepdf) {
            $line_first = fgets($filepdf);
            fclose($filepdf);
        } else {
            echo 'error opening the file.';
        }

        // extract number such as 1.4,1.5 from first read line of pdf file
        preg_match_all('!\d+!', $line_first, $matches);

        // save that number in a variable
        $pdfversion = implode('.', $matches[0]);
        // dd($pdfversion);
        if ($pdfversion > '1.4') {
            echo 'tidak bisa edit pdf diatas 1.4 pdf yang akan di edit versi:'.$pdfversion;
            // exit();
            // USE GHOSTSCRIPT IF PDF VERSION ABOVE 1.4 AND SAVE ANY PDF TO VERSION 1.4 , SAVE NEW PDF OF 1.4 VERSION TO NEW PATH
            // dd($source_file_new);
            $run_script = 'gs -dBATCH -dNOPAUSE -dQUIET -sDEVICE=pdfwrite -dCompatibilityLevel=1.4 -sOutputFile="'.$source_file.'" "'.$source_file.'"';

            // $run_script = 'gs -dBATCH -dNOPAUSE -q -sDEVICE=pdfwrite -sOutputFile="' . $source_file . '" "' . $source_file . '" version=1.4';
            $a = shell_exec($run_script);
            echo '<br>run_script:'.$run_script;
            echo '<br>convert'.$a;
            // exit();
        }
    }

    public function annotatedPdfMpdf($file, $annotations)
    {
        // $source_file = public_path() . '/document/pdf/' . $filename;
        // $source_file_new = public_path() . '/document/pdf/annotated/' . $filename;

        // dd($file, $source_file_new, $annotations);
        $file_name = $file->file_name;

        // Get Sub Folder Name
        $parsedUrl = parse_url($file->file_url);
        $host_url = $parsedUrl['host'] ?? '';
        $sub_folder = str_replace('.', '-', $host_url);

        $source_file = storage_path('app/public/'.$sub_folder.'/'.$file_name.'-'.$file->id.'.pdf');

        // Initialize mPDF
        $mpdf = new Mpdf([
            'tempDir' => storage_path('app/tmp'), // Set a writable directory
            // 'format' => [99.836111111111, 152.4] // hardcode
        ]);
        $pageCount = $mpdf->SetSourceFile($source_file);

        $annotation_per_page = [];
        foreach ($annotations as $key => $annotation) {
            $annotation_per_page[$annotation->page][] = $annotation;
        }

        for ($i = 1; $i <= $pageCount; $i++) {
            $tplId = $mpdf->ImportPage($i);
            $size = $mpdf->GetTemplateSize($tplId);
            // dd($size);
            $mpdf->AddPage($size['orientation'], '', '', '', '', 0, 0, 0, 0, 0, 0, $size['width'], $size['height'], [10, 10]);
            // $mpdf->AddPage('P','','','','',50,50,50,50,10,10);
            $mpdf->UseTemplate($tplId);

            if (@$annotation_per_page[$i]) {
                self::addAnnotation($mpdf, $annotation_per_page[$i], $size);
            }
        }

        // $mpdf->OutputHttpDownload($file_name.'.pdf');
        $mpdf->OutputHttpInline();

        // unlink($tempFile);

        // Return the generated PDF for download
        // return response()->download($pdfPath);
    }

    public function annotatedPdfFpdi($file, $annotations, $path_folder, $pixel)
    {
        $file_name = $file->file_name;

        $source_file = $path_folder.$file_name.'-'.$file->id.'.pdf';
        $source_file_new = $path_folder.'final/'.$file_name.'-'.$file->id.'.pdf';

        // initiate FPDI
        $pdf = new Fpdi;
        // remove default header/footer
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);

        $annotation_per_page = [];
        foreach ($annotations as $key => $annotation) {
            $annotation_per_page[$annotation->page][] = $annotation;
        }

        $pageCount = $pdf->setSourceFile($source_file);
        $pdf->SetFont('helvetica', '', 20);
        $pdf->SetTextColor(255, 0, 0);
        $pdf->SetFillColor(255, 0, 0);
        $pdf->SetMargins(0, 0, 0, 0);

        // $page_pixel = self::getPagePixel($file, $path_folder);

        for ($pageNo = 1; $pageNo <= $pageCount; $pageNo++) {
            $templateId = $pdf->ImportPage($pageNo);
            $size = $pdf->GetTemplateSize($templateId);
            $pdf->AddPage($size['orientation'], [$size['width'], $size['height']]);
            $pdf->useTemplate($templateId);
            if (@$annotation_per_page[$pageNo]) {
                self::addAnnotation($pdf, $annotation_per_page[$pageNo], $size, $pixel);
            }
        }

        // Set headers and output PDF for download
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="output.pdf"');
        header('Content-Transfer-Encoding: binary');
        header('Content-Length: '.strlen($pdf->Output($source_file_new, 'S')));
        // echo $pdf->Output('', 'S');
        $pdf->Output($source_file_new, 'I');
        // $pdf->Output($source_file_new, 'FI');
    }

    public function addAnnotation($pdf, $annotations, $page_size, $page_pixel)
    {
        $dpi = 147;
        // $dpi = 98;
        // $dpi = 150;
        // dd($page_size);
        $page_width = $page_size['width']; // 210 - page width
        // $page_width_pixel = $page_width * $dpi / 25.4; // page width pixel
        // $page_width_pixel = $page_pixel['width'] / 2; // page width pixel
        $page_width_pixel = $page_pixel[0];
        $page_height_pixel = $page_pixel[1];

        // 577.79166666667 x 882.0 pdf

        // 578 x 882 = 147dpi png
        // 283 x 432 = 72dpi png
        $page_height = $page_size['height']; // 297 - page height
        // $page_height_pixel = $page_height * $dpi / 25.4; // page height pixel
        // $page_height_pixel = $page_pixel['height']  / 2; // page height pixel
        // dd($page_width_pixel * 2 + 24, $page_height_pixel * 2 + 36);

        $pxl_per_mm_w = $page_width_pixel / $page_width;
        $pxl_per_mm_h = $page_height_pixel / $page_height;

        // dd($page_width, $page_height);

        if ($annotations) {
            foreach ($annotations as $annotation) {
                $pdf->SetTextColor(255, 0, 0);
                $pdf->SetFillColor(255, 0, 0);
                $pdf->SetDrawColor(255, 0, 0);
                $pdf->SetLineWidth(0.5);
                if ($annotation->parent) {
                    $annotation_parent = DB::table('pdf_annotate')->select('*')->where('annotate_id', $annotation->parent)->first();
                    $rect = json_decode($annotation_parent->annotate_rect_real);
                    // dd($rect);
                } else {
                    $rect = json_decode($annotation->rect_real);
                }

                switch ($annotation->type) {
                    case 'Rectangle':
                        [$x1, $y1, $x2, $y2] = $rect;

                        $w = ($x2 - $x1) / $pxl_per_mm_w;
                        $h = ($y2 - $y1) / $pxl_per_mm_h;
                        $x1 = ($x1) / $pxl_per_mm_w;
                        $y1 = ($y1) / $pxl_per_mm_h;
                        // dd($x1, $y1, $w, $h);
                        $pdf->Rect($x1, $y1, $w, $h, 'D');
                        break;
                    case 'Line':
                        $style = json_decode($annotation->style);

                        [$x1, $y1, $x2, $y2] = $rect;
                        $x1 = $x1 / $pxl_per_mm_w + 3;
                        $y1 = $y1 / $pxl_per_mm_h + 3;
                        $x2 = $x2 / $pxl_per_mm_w + 3;
                        $y2 = $y2 / $pxl_per_mm_h + 3;

                        if ($style->linePos == 1) {
                            $pdf->Line($x1, $y1, $x2, $y2);
                        } else {
                            $pdf->Line($x2, $y1, $x1, $y2); // line from right
                        }
                        break;
                    case 'Comment':
                        [$x1, $y1] = $rect;

                        $x1 = $x1 / $pxl_per_mm_w;
                        $y1 = $y1 / $pxl_per_mm_h;

                        $pdf->Annotation($x1, $y1 - 2, 0, 0, $annotation->content, ['Subtype' => 'Text', 'Name' => 'Comment', 'T' => $annotation->username, 'Subj' => 'example', 'C' => [255, 255, 0]]);
                        break;
                    case 'Reply':
                        [$x1, $y1] = $rect;

                        $x1 = $x1 / $pxl_per_mm_w;
                        $y1 = $y1 / $pxl_per_mm_h;

                        $pdf->Annotation($x1, $y1, 0, 0, $annotation->content, ['Subtype' => 'Text', 'Name' => 'Comment', 'T' => $annotation->username, 'Subj' => 'example', 'C' => [255, 255, 0]]);
                        break;
                    case 'Circle':
                        [$x1, $y1, $x2, $y2] = $rect;

                        $xc = ($x1 + (($x2 - $x1) / 2)) / $pxl_per_mm_w + 1;
                        $yc = ($y1 + (($y2 - $y1) / 2)) / $pxl_per_mm_h + 2;

                        $rw = (($x2 - $x1) / 2 + 2) / $pxl_per_mm_w;
                        $rh = (($y2 - $y1) / 2 + 2) / $pxl_per_mm_h;

                        $pdf->Ellipse($xc, $yc, $rw, $rh);
                        break;
                    case 'Signature':
                        [$x1, $y1, $x2, $y2] = $rect;

                        // $img_w = 500;
                        // $img_h = 150;
                        // $w = $img_w / $pxl_per_mm_w;
                        // $h = $img_h / $pxl_per_mm_h;
                        // $x1 = ($x1 + 2) / $pxl_per_mm_w;
                        // $y1 = ($y1 + 3) / $pxl_per_mm_h;

                        $w = ($x2 - $x1) / $pxl_per_mm_w;
                        $h = ($y2 - $y1) / $pxl_per_mm_h;
                        $x1 = ($x1) / $pxl_per_mm_w + 2;
                        $y1 = ($y1) / $pxl_per_mm_h + 3;

                        // $path = $annotation->content;
                        $path = public_path('img/signature/signature.png');
                        // dd($path);

                        $pdf->Image($path, $x1, $y1, $w, $h);
                        break;
                    case 'Arrow':
                        [$x1, $y1, $x2, $y2] = $rect;
                        // dd($x1, $y1, $x2, $y2);
                        // [153.5,446,253.5,496]

                        $w = ($x2 - $x1) / $pxl_per_mm_w;
                        $h = ($y2 - $y1) / $pxl_per_mm_h;
                        $x1 = ($x1) / $pxl_per_mm_w + 2;
                        $y1 = ($y1) / $pxl_per_mm_h + 3;
                        // dd($w,$h);
                        $path = public_path('vendor/pdfviewer/web/images/arrow-annotation.png');

                        // $pdf->Image($path, $x1, $y1, $w, $h);
                        break;
                    case 'Textbox':
                        [$x1, $y1, $x2, $y2] = $rect;
                        $style = json_decode($annotation->style);

                        $w = ($x2 - $x1) / $pxl_per_mm_w;
                        $h = ($y2 - $y1) / $pxl_per_mm_h;
                        $x = ($x1) / $pxl_per_mm_w + 3;
                        $y = ($y1) / $pxl_per_mm_h + 4;

                        // $x = 10; // X position
                        // $y = 20; // Y position
                        // $width = 150; // Width of the border box
                        // $height = 20; // Height of the border box
                        // dd($x1, $y1, $x2, $y2, $pxl_per_mm_w, $pxl_per_mm_h);
                        // dd($x, $y, $w, $h);
                        // dd($page_size);
                        // Draw the border around the text
                        $pdf->SetFont('Times', '', 10.5); // Font Family, , Size
                        $pdf->SetLineWidth(0.1); // Border thickness
                        // $pdf->Rect($x, $y, 51, 5); // Draw the rectangle

                        // Position the text inside the border
                        // $pdf->SetXY(0, 260); // Slightly offset from the border

                        $text = '<div style="'.$style->border.'">'.$annotation->content.'</div>';
                        // dd($text);
                        // Add the text annotation
                        $pdf->writeHTMLCell(10, 0, $x, $y, $text, 1, 0, 0, true, 'J', true);
                        // $pdf->writeHTMLCell(0, 0, 200, 250, $annotation->content, 0, 1, 0, true, '', true);

                        break;
                    case 'Highlight':
                        [$x1, $y1, $x2, $y2] = $rect;

                        $w = ($x2 - $x1) / $pxl_per_mm_w + 1;
                        $h = ($y2 - $y1) / $pxl_per_mm_h + 1;
                        $x1 = ($x1) / $pxl_per_mm_w + 1;
                        $y1 = ($y1) / $pxl_per_mm_h + 2;

                        $pdf->SetAlpha(0.5);
                        $pdf->Rect($x1, $y1, $w, $h, 'F', '', [255, 255, 153]);
                        break;
                }
            }

            //     // $mpdf->Annotation(
            //     //     "Text annotation example\nCharacters test:\xd1\x87\xd0\xb5 \xd0\xbf\xd1\x83\xd1\x85\xd1\x8a\xd1\x82",
            //     //     145, 24, 'Comment', "Ian Back", "My Subject",
            //     //     0.7, array(127, 127, 255)
            //     // );
        }
    }

    public function getPagePixel($file, $path_folder)
    {
        $file_name = $file->file_name;

        $source_file = $path_folder.$file_name.'-'.$file->id.'.pdf';
        $source_file_new = $path_folder.'temp-png/'.$file_name.'-'.$file->id.'.png';

        // if (!file_exists($source_file_new)) {
        $new_temp_path = $path_folder.'temp-png/';

        if (! file_exists($new_temp_path)) {
            mkdir($new_temp_path, 0777, true);
        }
        // -resize WIDTHxHEIGHT
        $run_script = 'convert -density 72 '.$source_file.'[0] '.$source_file_new;
        // $run_script = 'magick '. $source_file .'[0] -format "%x x %y" info:';
        // $run_script = 'convert '. $source_file .'[0] -resize ' . $page_size['width'] . 'x' . $page_size['height'] . ' ' . $source_file_new;
        // dd($run_script);
        $a = shell_exec($run_script);
        // }

        $image = imagecreatefrompng($source_file_new);
        $page_pixel['width'] = imagesx($image);
        $page_pixel['height'] = imagesy($image);
        // dd($page_pixel);

        imagedestroy($image);

        return $page_pixel;
    }

    public function getResponseUrl(Request $request)
    {
        $file_url = $request->file_url;
        $refresh = @$request->refresh;

        $file_data = DB::table('ma_file_manager')->where('file_url', $file_url)->first();

        // Get Sub Folder Name
        $parsedUrl = parse_url($file_url);
        $host_url = $parsedUrl['host'] ?? '';
        $sub_folder = str_replace('.', '-', $host_url);

        // Jika hit melalui viewer akan selalu masuk ke kondisi if pertama
        // Karena data sudah di save pada fungsi getFiledata
        // Jika hit melalui url langsung akan ke fungsi else
        if ($file_data) {

            $file_name = $file_data->file_name;

            if ($refresh) {
                $path = storage_path('app/public/'.$sub_folder);

                if (! file_exists($path)) {
                    mkdir($path, 0777, true);
                }

                $filePath = $sub_folder.'/'.$file_name.'-'.$file_data->id.'.pdf';
                if (! Storage::disk('public')->exists($filePath)) {
                    $response_get_url = Http::get($file_url);

                    if ($response_get_url->successful()) {
                        Storage::disk('public')->put($filePath, $response_get_url->body());
                        chmod(Storage::disk('public')->path($filePath), 0777);
                    }
                }
            }

            $source_file = Storage::disk('public')->get($sub_folder.'/'.$file_name.'-'.$file_data->id.'.pdf');

            $response = $source_file;
        } else {
            $response = Http::timeout(120)->get($file_url);

            if ($refresh) {
                $path = storage_path('app/public/'.$sub_folder);

                if (! file_exists($path)) {
                    mkdir($path, 0777, true);
                }

                $file = DB::table('ma_file_manager')
                    ->select('id', 'file_url', 'file_name')
                    ->where('file_url', $file_url)
                    ->first();

                $filePath = $sub_folder.'/'.$file->file_name.'-'.$file->id.'.pdf';
                if (! Storage::disk('public')->exists($filePath)) {

                    if ($response->successful()) {
                        Storage::disk('public')->put($filePath, $response->body());
                        chmod(Storage::disk('public')->path($filePath), 0777);
                    }
                }
            }
            $response = $response->body();
        }

        return $response;
    }
}
