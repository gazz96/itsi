<?php
/**
 * LP2M Reward Receiver — public submission endpoint for Reward Jurnal.
 *
 * Accepts POST /lp2m/v1/reward-jurnal (multipart/form-data) and stores each
 * submission as a `reward_jurnal` post + meta + taxonomy terms + uploaded file
 * attachments. Categories are read from the dynamic taxonomies
 * (kategori_jurnal / kategori_buku / kategori_haki / kategori_seminar).
 *
 * @package itsi
 */

defined( 'ABSPATH' ) || exit;

class ITSI_LP2M_Reward_Receiver {

	/** Batas ukuran file upload (byte) — 10 MB per file. */
	public const MAX_UPLOAD_BYTES = 10 * 1024 * 1024;

	/** Jenis karya yang diperbolehkan. */
	public const JENIS_REWARD = array( 'artikel', 'buku', 'haki', 'seminar' );

	/** Batas submit per IP per window (menit & jumlah). */
	private const RATE_LIMIT_COUNT = 5;
	private const RATE_LIMIT_MINUTES = 15;

	/**
	 * Batas total berkas per kiriman — dibatasi `max_file_uploads` PHP karena
	 * berkas di atas batas itu DIBUANG diam-diam oleh PHP sebelum sampai ke WP.
	 */
	public static function max_total_uploads(): int {
		$ini = (int) ini_get( 'max_file_uploads' );
		if ( $ini <= 0 ) {
			$ini = 20;
		}
		return max( 1, min( $ini, 50 ) );
	}

	/** Tipe MIME gambar yang diizinkan (untuk field pdf/image). */
	private const IMAGE_MIMES = array( 'image/jpeg', 'image/png' );

	public function init(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes(): void {
		register_rest_route(
			'lp2m/v1',
			'/reward-jurnal',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_submit' ),
				'permission_callback' => array( $this, 'check_rate_limit' ),
			)
		);

		register_rest_route(
			'lp2m/v1',
			'/reward-jurnal/categories',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'handle_categories' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			'lp2m/v1',
			'/reward-jurnal/period',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'handle_period' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/** Rate limit sederhana per IP lewat transient. */
	public function check_rate_limit( \WP_REST_Request $request ): bool|\WP_Error {
		$ip    = (string) ( $_SERVER['REMOTE_ADDR'] ?? 'unknown' );
		$key   = 'lp2m_reward_rl_' . md5( $ip );
		$count = (int) get_transient( $key );

		if ( $count >= self::RATE_LIMIT_COUNT ) {
			return new \WP_Error( 'rate_limited', 'Terlalu banyak pengajuan. Coba lagi nanti.', array( 'status' => 429 ) );
		}

		set_transient( $key, $count + 1, self::RATE_LIMIT_MINUTES * MINUTE_IN_SECONDS );
		return true;
	}

	/** Kategori dinamis + pilihan jenis reward untuk wizard SPA. */
	public function handle_categories(): \WP_REST_Response {
		$taxonomies = array( 'kategori_jurnal', 'kategori_buku', 'kategori_haki', 'kategori_seminar' );
		$out        = array(
			'success'      => true,
			'jenis_reward' => array(
				array( 'value' => 'artikel', 'label' => 'Artikel / Jurnal' ),
				array( 'value' => 'buku', 'label' => 'Buku' ),
				array( 'value' => 'haki', 'label' => 'HAKI (Hak Kekayaan Intelektual)' ),
				array( 'value' => 'seminar', 'label' => 'Seminar' ),
			),
			// Batas yang dipakai wizard (repeater artikel + total berkas per kiriman).
			'limits'       => array(
				'max_artikel'       => function_exists( 'itsi_reward_max_artikel' ) ? itsi_reward_max_artikel() : 10,
				'max_files_per_item' => 5,
				'max_total_files'   => self::max_total_uploads(),
			),
		);

		foreach ( $taxonomies as $tax ) {
			$terms = get_terms(
				array(
					'taxonomy'   => $tax,
					'hide_empty' => false,
				)
			);
			$list  = array();
			if ( ! is_wp_error( $terms ) ) {
				foreach ( $terms as $term ) {
					$list[] = array(
						'id'    => (int) $term->term_id,
						'name'  => $term->name,
						'slug'  => $term->slug,
						'count' => (int) $term->count,
					);
				}
			}
			$out[ $tax ] = $list;
		}

		return new \WP_REST_Response( $out, 200 );
	}

	/** Periode pengajuan (open/closed) — dipakai wizard SPA & enforcement submit. */
	public function handle_period(): \WP_REST_Response {
		return new \WP_REST_Response( $this->period_status(), 200 );
	}

	/**
	 * Hitung status periode dari option `lp2m_reward_period_start` / `_end`
	 * (format Y-m-d, diatur di LP2M → Settings → Reward).
	 * Kosong = tidak dibatasi (selalu terbuka).
	 */
	private function period_status(): array {
		$start = trim( (string) get_option( 'lp2m_reward_period_start', '' ) );
		$end   = trim( (string) get_option( 'lp2m_reward_period_end', '' ) );
		$today = wp_date( 'Y-m-d' );

		$open    = true;
		$message = 'Masa pengajuan sedang dibuka.';

		if ( '' !== $start && $today < $start ) {
			$open    = false;
			$message = 'Masa pengajuan belum dibuka. Pengajuan dibuka mulai tanggal ' . $start . '.';
		} elseif ( '' !== $end && $today > $end ) {
			$open    = false;
			$message = 'Masa pengajuan telah berakhir pada tanggal ' . $end . '.';
		}

		return array(
			'success' => true,
			'open'    => $open,
			'start'   => $start,
			'end'     => $end,
			'message' => $message,
		);
	}

	public function handle_submit( \WP_REST_Request $request ): \WP_REST_Response {
		// Periode pengajuan — tolak bila di luar jendela yang diatur admin.
		$period = $this->period_status();
		if ( ! $period['open'] ) {
			return new \WP_REST_Response(
				array( 'success' => false, 'closed' => true, 'message' => $period['message'] ),
				403
			);
		}

		$params = $this->sanitize_input( $request->get_params() );
		$errors = $this->validate( $params );

		if ( ! empty( $errors ) ) {
			return new \WP_REST_Response( array( 'success' => false, 'errors' => $errors ), 400 );
		}

		// ── File upload (multipart/form-data) ──
		// Tiap seksi (artikel/buku/haki/seminar) punya baris sendiri dengan file
		// per baris: `{seksi}_files[i][slot][]`. Klien lama yang masih mengirim
		// field datar (judul_buku + cover_depan_buku, dst) tetap didukung.
		$files   = $request->get_file_params();
		$uploads = array();
		$nama    = (string) ( $params['nama_dosen'] ?? '' );
		$config  = $this->file_fields();

		foreach ( itsi_reward_sections() as $kind => $section ) {
			$rows           = is_array( $params[ $kind ] ?? null ) ? $params[ $kind ] : array();
			$uploads[ $kind ] = array();

			if ( 'multi' === ( $params[ $kind . '_format' ] ?? 'legacy' ) && ! empty( $rows ) ) {
				$tree = $this->reshape_files( $files[ $kind . '_files' ] ?? array() );
				foreach ( array_keys( $rows ) as $i ) {
					$node = is_array( $tree[ $i ] ?? null ) ? $tree[ $i ] : array();
					$row  = array();
					foreach ( (array) $section['slots'] as $file_key => $slot ) {
						$max             = ( 'bukti' === $slot ) ? 1 : null;
						$row[ $file_key ] = $this->upload_entries(
							$this->file_entry_list( $node[ $slot ] ?? array() ),
							$config[ $file_key ],
							$nama,
							$errors,
							$kind . '.' . $i . '.' . $file_key,
							$max
						);
					}
					foreach ( (array) $section['required_files'] as $req ) {
						if ( empty( $row[ $req ] ) && empty( $errors[ $kind . '.' . $i . '.' . $req ] ) ) {
							$errors[ $kind . '.' . $i . '.' . $req ] = $config[ $req ]['label'] . ' wajib diunggah.';
						}
					}
					$uploads[ $kind ][ $i ] = $row;
				}
			} else {
				// Klien lama: file flat di level atas (hanya untuk seksi terisi).
				foreach ( (array) $section['files'] as $file_key ) {
					$entries = $this->normalize_files( $files, $file_key );
					if ( empty( $entries ) ) {
						continue;
					}
					$ids = $this->upload_entries( $entries, $config[ $file_key ], $nama, $errors, $file_key );
					if ( ! empty( $ids ) ) {
						$uploads[ $file_key ] = $ids;
					}
				}
				if ( ! empty( $rows ) ) {
					foreach ( (array) $section['required_files'] as $req ) {
						if ( empty( $uploads[ $req ] ) && empty( $errors[ $req ] ) ) {
							$errors[ $req ] = $config[ $req ]['label'] . ' wajib diunggah.';
						}
					}
				}
			}
		}

		if ( ! empty( $errors ) ) {
			// Bersihkan file yang sudah terlanjur terunggah pada request yang gagal.
			$this->cleanup_uploads( $uploads );
			return new \WP_REST_Response( array( 'success' => false, 'errors' => $errors ), 400 );
		}

		$post_id = $this->save_submission( $params, $uploads );
		if ( is_wp_error( $post_id ) || ! $post_id ) {
			$err = is_wp_error( $post_id ) ? $post_id->get_error_message() : 'Gagal menyimpan data.';
			return new \WP_REST_Response( array( 'success' => false, 'message' => $err ), 500 );
		}

		$this->send_admin_email( $params, $post_id );

		return new \WP_REST_Response(
			array(
				'success' => true,
				'message' => 'Pengajuan Reward Jurnal berhasil dikirim.',
				'post_id' => $post_id,
			),
			201
		);
	}

	/* ── Sanitasi & validasi ── */

	private function sanitize_input( array $params ): array {
		$text    = array( 'nama_dosen', 'no_whatsapp', 'judul_artikel', 'judul_buku', 'judul_haki', 'nomor_dokumen_haki', 'penyelenggara_seminar', 'judul_paper_seminar' );
		$urls    = array( 'url_artikel', 'url_buku' );
		$term_ids = array( 'kategori_jurnal_id', 'kategori_buku_id', 'kategori_haki_id', 'kategori_seminar_id' );
		$term_new = array( 'kategori_jurnal_new', 'kategori_buku_new', 'kategori_haki_new', 'kategori_seminar_new' );

		$out = array();
		foreach ( $text as $k ) {
			$out[ $k ] = isset( $params[ $k ] ) && is_string( $params[ $k ] ) ? sanitize_text_field( $params[ $k ] ) : '';
		}
		foreach ( $urls as $k ) {
			$out[ $k ] = isset( $params[ $k ] ) && is_string( $params[ $k ] ) ? esc_url_raw( $params[ $k ] ) : '';
		}
		foreach ( $term_ids as $k ) {
			$out[ $k ] = isset( $params[ $k ] ) ? absint( $params[ $k ] ) : 0;
		}
		foreach ( $term_new as $k ) {
			$out[ $k ] = isset( $params[ $k ] ) && is_string( $params[ $k ] ) ? sanitize_text_field( $params[ $k ] ) : '';
		}
		$jenis = isset( $params['jenis_reward'] ) ? sanitize_text_field( $params['jenis_reward'] ) : '';
		$out['jenis_reward'] = in_array( $jenis, self::JENIS_REWARD, true ) ? $jenis : '';

		// ── Baris per seksi (artikel/buku/haki/seminar) ──
		// Format baru: {seksi}[i][teks|{tax}_id|{tax}_new]. Klien lama yang masih
		// mengirim satu baris di field datar dibungkus menjadi satu baris.
		foreach ( itsi_reward_sections() as $kind => $section ) {
			$tax                    = (string) $section['taxonomy'];
			$out[ $kind ]           = array();
			$out[ $kind . '_format' ] = 'legacy';

			if ( isset( $params[ $kind ] ) && is_array( $params[ $kind ] ) ) {
				$out[ $kind . '_format' ] = 'multi';
				foreach ( $params[ $kind ] as $row ) {
					if ( ! is_array( $row ) ) {
						continue;
					}
					$item = array();
					foreach ( (array) $section['text'] as $item_key => $legacy_key ) {
						$value            = isset( $row[ $item_key ] ) && is_string( $row[ $item_key ] ) ? $row[ $item_key ] : '';
						$item[ $item_key ] = ( 'url' === $item_key ) ? esc_url_raw( $value ) : sanitize_text_field( $value );
					}
					$item[ $tax . '_id' ]  = isset( $row[ $tax . '_id' ] ) ? absint( $row[ $tax . '_id' ] ) : 0;
					$item[ $tax . '_new' ] = isset( $row[ $tax . '_new' ] ) && is_string( $row[ $tax . '_new' ] ) ? sanitize_text_field( $row[ $tax . '_new' ] ) : '';

					// Baris kosong (ditinggal dari repeater) tidak ikut disimpan.
					$blank = true;
					foreach ( array_keys( (array) $section['text'] ) as $item_key ) {
						if ( '' !== (string) $item[ $item_key ] ) {
							$blank = false;
							break;
						}
					}
					if ( $blank && 0 === $item[ $tax . '_id' ] && '' === $item[ $tax . '_new' ] ) {
						continue;
					}
					$out[ $kind ][] = $item;
				}
			}

			// Klien lama: satu baris di field datar.
			if ( empty( $out[ $kind ] ) ) {
				$legacy = array();
				$filled = false;
				foreach ( (array) $section['text'] as $item_key => $legacy_key ) {
					$value               = (string) ( $out[ $legacy_key ] ?? '' );
					$legacy[ $item_key ] = $value;
					if ( '' !== $value ) {
						$filled = true;
					}
				}
				$legacy[ $tax . '_id' ]  = (int) ( $out[ $tax . '_id' ] ?? 0 );
				$legacy[ $tax . '_new' ] = (string) ( $out[ $tax . '_new' ] ?? '' );
				if ( $filled || $legacy[ $tax . '_id' ] > 0 || '' !== $legacy[ $tax . '_new' ] ) {
					$out[ $kind ][] = $legacy;
				}
			}
		}

		return $out;
	}

	private function validate( array $params ): array {
		$errors = array();

		// Data diri (wajib).
		if ( '' === $params['nama_dosen'] ) {
			$errors['nama_dosen'] = 'Nama dosen wajib diisi.';
		}
		if ( '' === $params['no_whatsapp'] ) {
			$errors['no_whatsapp'] = 'Nomor HP / WhatsApp wajib diisi.';
		}

		// Baris per seksi: jumlah, teks wajib, dan kategori wajib per baris.
		$max = itsi_reward_max_items();
		foreach ( itsi_reward_sections() as $kind => $section ) {
			$rows = is_array( $params[ $kind ] ?? null ) ? $params[ $kind ] : array();
			$tax  = (string) $section['taxonomy'];

			if ( ! empty( $section['required'] ) && empty( $rows ) ) {
				$errors[ $kind ] = 'Minimal satu ' . strtolower( (string) $section['label'] ) . ' wajib diisi.';
				continue;
			}
			if ( count( $rows ) > $max ) {
				$errors[ $kind ] = 'Maksimal ' . $max . ' ' . strtolower( (string) $section['label'] ) . ' per pengajuan.';
				continue;
			}

			foreach ( $rows as $i => $item ) {
				foreach ( (array) $section['required_text'] as $item_key => $label ) {
					if ( '' === (string) ( $item[ $item_key ] ?? '' ) ) {
						$errors[ $kind . '.' . $i . '.' . $item_key ] = $label . ' wajib diisi.';
					}
				}
				// Kategori wajib untuk artikel/buku/haki (seminar opsional).
				if ( ! empty( $section['required'] )
					&& empty( $item[ $tax . '_id' ] )
					&& '' === trim( (string) ( $item[ $tax . '_new' ] ?? '' ) ) ) {
					$errors[ $kind . '.' . $i . '.' . $tax . '_id' ] = 'Kategori ' . str_replace( 'kategori_', '', $tax ) . ' wajib dipilih atau diisi.';
				}
			}
		}


		return $errors;
	}

	/* ── File helpers ── */

	private function file_fields(): array {
		return array(
			'file_artikel'          => array( 'max' => 5, 'types' => array( 'pdf' ), 'label' => 'File Artikel' ),
			'file_proposal_artikel' => array( 'max' => 5, 'types' => array( 'pdf' ), 'label' => 'File Proposal Penelitian dari Artikel' ),
			'bukti_bayar'           => array( 'max' => 1, 'types' => array( 'pdf', 'image' ), 'label' => 'Bukti Bayar' ),
			'cover_depan_buku'      => array( 'max' => 1, 'types' => array( 'pdf' ), 'label' => 'Cover Depan Buku' ),
			'halaman_isbn'          => array( 'max' => 1, 'types' => array( 'pdf', 'image' ), 'label' => 'Halaman ISBN' ),
			'bukti_bayar_buku'      => array( 'max' => 1, 'types' => array( 'pdf', 'image' ), 'label' => 'Bukti Bayar Biaya Penerbitan Buku' ),
			'sertifikat_haki'       => array( 'max' => 1, 'types' => array( 'pdf', 'image' ), 'label' => 'Sertifikat HAKI' ),
			'bukti_bayar_haki'      => array( 'max' => 1, 'types' => array( 'pdf', 'image' ), 'label' => 'Bukti Pembayaran Biaya Penerbitan HAKI' ),
			'sertifikat_pemateri'   => array( 'max' => 1, 'types' => array( 'pdf', 'image' ), 'label' => 'Sertifikat Pemateri Seminar' ),
			'dokumentasi_seminar'   => array( 'max' => 1, 'types' => array( 'pdf', 'image' ), 'label' => 'Dokumentasi Seminar' ),
		);
	}

	/** Normalisasi entry $_FILES (single atau multi `[]`) menjadi array of file. */
	private function normalize_files( array $file_params, string $key ): array {
		if ( empty( $file_params[ $key ] ) ) {
			return array();
		}
		$entry = $file_params[ $key ];

		if ( isset( $entry['name'] ) && is_string( $entry['name'] ) ) {
			$err = (int) ( $entry['error'] ?? UPLOAD_ERR_NO_FILE );
			if ( UPLOAD_ERR_NO_FILE === $err ) {
				return array();
			}
			return array( $entry );
		}

		if ( isset( $entry['name'] ) && is_array( $entry['name'] ) ) {
			$out   = array();
			$count = count( $entry['name'] );
			for ( $i = 0; $i < $count; $i++ ) {
				$out[] = array(
					'name'     => $entry['name'][ $i ] ?? '',
					'type'     => $entry['type'][ $i ] ?? '',
					'tmp_name' => $entry['tmp_name'][ $i ] ?? '',
					'error'    => (int) ( $entry['error'][ $i ] ?? UPLOAD_ERR_NO_FILE ),
					'size'     => (int) ( $entry['size'][ $i ] ?? 0 ),
				);
			}
			return $out;
		}

		return array();
	}

	/**
	 * Ubah struktur $_FILES bersarang (artikel_files[i][artikel][]) menjadi tree
	 * berisi entry file per leaf, mis. [0]['artikel'][0] = entry.
	 */
	private function reshape_files( $node ): array {
		if ( ! is_array( $node ) || ! isset( $node['name'] ) ) {
			return array();
		}
		if ( ! is_array( $node['name'] ) ) {
			return $node; // leaf: satu entry file.
		}
		$out = array();
		foreach ( array_keys( $node['name'] ) as $key ) {
			$child = array();
			foreach ( array( 'name', 'type', 'tmp_name', 'error', 'size' ) as $prop ) {
				$child[ $prop ] = $node[ $prop ][ $key ] ?? '';
			}
			$out[ $key ] = $this->reshape_files( $child );
		}
		return $out;
	}

	/** Normalisasi node hasil reshape_files menjadi daftar entry file. */
	private function file_entry_list( $node ): array {
		if ( ! is_array( $node ) || empty( $node ) ) {
			return array();
		}
		if ( isset( $node['name'] ) && is_string( $node['name'] ) ) {
			return array( $node );
		}
		$out = array();
		foreach ( $node as $item ) {
			if ( is_array( $item ) && isset( $item['name'] ) && is_string( $item['name'] ) ) {
				$out[] = $item;
			}
		}
		return $out;
	}

	/**
	 * Unggah sekumpulan entry file untuk satu field.
	 *
	 * @return array Attachment IDs (kosong bila tidak ada file / ada error).
	 */
	private function upload_entries( array $entries, array $cfg, string $nama, array &$errors, string $error_key, ?int $max_override = null ): array {
		$entries = array_values(
			array_filter(
				$entries,
				static function ( $entry ) {
					return is_array( $entry ) && UPLOAD_ERR_NO_FILE !== (int) ( $entry['error'] ?? UPLOAD_ERR_NO_FILE );
				}
			)
		);
		if ( empty( $entries ) ) {
			return array();
		}

		$max = $max_override ?? (int) $cfg['max'];
		if ( count( $entries ) > $max ) {
			$errors[ $error_key ] = $cfg['label'] . ' maksimal ' . $max . ' file.';
			return array();
		}

		$ids = array();
		foreach ( $entries as $entry ) {
			$up = $this->handle_file_upload( $entry, $cfg, $nama );
			if ( is_wp_error( $up ) ) {
				$errors[ $error_key ] = $up->get_error_message();
				return array();
			}
			$ids[] = $up;
		}
		return $ids;
	}

	/** Hapus attachment hasil upload yang gagal (termasuk file artikel per baris). */
	private function cleanup_uploads( array $uploads ): void {
		foreach ( $uploads as $value ) {
			if ( is_array( $value ) ) {
				$this->cleanup_uploads( $value );
				continue;
			}
			$id = (int) $value;
			if ( $id > 0 ) {
				wp_delete_attachment( $id, true );
			}
		}
	}

	/** Validasi + simpan satu file ke media library. Return attachment ID atau WP_Error. */
	private function handle_file_upload( array $file, array $cfg, string $nama ): int|\WP_Error {
		if ( ! function_exists( 'wp_handle_upload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}

		$error = (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE );
		if ( UPLOAD_ERR_OK !== $error ) {
			if ( UPLOAD_ERR_INI_SIZE === $error || UPLOAD_ERR_FORM_SIZE === $error ) {
				return new \WP_Error( 'upload_too_large', $cfg['label'] . ' melebihi batas server.' );
			}
			return new \WP_Error( 'upload_failed', 'Upload ' . $cfg['label'] . ' gagal (kode ' . $error . ').' );
		}

		$tmp = (string) ( $file['tmp_name'] ?? '' );
		if ( '' === $tmp || ! is_file( $tmp ) || ! is_readable( $tmp ) || ! is_uploaded_file( $tmp ) ) {
			return new \WP_Error( 'upload_invalid', 'File ' . $cfg['label'] . ' tidak valid.' );
		}

		$size = (int) ( $file['size'] ?? 0 );
		if ( $size <= 0 ) {
			return new \WP_Error( 'upload_empty', 'File ' . $cfg['label'] . ' kosong.' );
		}
		if ( $size > self::MAX_UPLOAD_BYTES ) {
			return new \WP_Error( 'upload_too_large', $cfg['label'] . ' maksimal 10 MB.' );
		}

		// Deteksi isi file: PDF (magic bytes) atau gambar (getimagesize).
		$head  = (string) file_get_contents( $tmp, false, null, 0, 5 );
		$is_pdf = ( '%PDF-' === $head );
		$img    = @getimagesize( $tmp );
		$is_img = false !== $img && in_array( (string) ( $img['mime'] ?? '' ), self::IMAGE_MIMES, true );

		// Lapisan kedua (defense-in-depth): deteksi MIME via finfo & tolak tegas
		// tipe berbahaya (PHP/HTML/JS/SVG/shell/executable) — cegah injeksi dari
		// dalam bila server salah menuliskan berkas kiriman.
		if ( function_exists( 'finfo_open' ) ) {
			$finfo     = finfo_open( FILEINFO_MIME_TYPE );
			$mime_type = $finfo ? (string) finfo_file( $finfo, $tmp ) : '';
			if ( $finfo ) {
				finfo_close( $finfo );
			}
			$dangerous = array(
				'application/x-php', 'application/x-httpd-php', 'text/x-php',
				'text/html', 'application/xhtml+xml',
				'application/javascript', 'text/javascript', 'text/x-javascript',
				'image/svg+xml',
				'application/x-sh', 'text/x-shellscript', 'application/x-executable',
				'application/x-msdownload', 'application/x-dosexec',
			);
			if ( '' !== $mime_type && in_array( $mime_type, $dangerous, true ) ) {
				return new \WP_Error( 'upload_dangerous', 'File ' . $cfg['label'] . ' tidak diizinkan (tipe berbahaya).' );
			}
			if ( $is_pdf && '' !== $mime_type && 'application/pdf' !== $mime_type ) {
				return new \WP_Error( 'upload_bad_type', $cfg['label'] . ' bukan PDF asli.' );
			}
			if ( $is_img && '' !== $mime_type && ! in_array( $mime_type, self::IMAGE_MIMES, true ) ) {
				return new \WP_Error( 'upload_bad_type', $cfg['label'] . ' bukan gambar asli.' );
			}
		}

		$allowed_pdf   = in_array( 'pdf', $cfg['types'], true );
		$allowed_image = in_array( 'image', $cfg['types'], true );

		if ( $is_pdf && ! $allowed_pdf ) {
			return new \WP_Error( 'upload_bad_type', $cfg['label'] . ' tidak boleh PDF.' );
		}
		if ( $is_img && ! $allowed_image ) {
			return new \WP_Error( 'upload_bad_type', $cfg['label'] . ' harus PDF.' );
		}
		if ( ! $is_pdf && ! $is_img ) {
			return new \WP_Error( 'upload_bad_type', $cfg['label'] . ' harus PDF' . ( $allowed_image ? ' atau gambar (JPG/PNG)' : '' ) . '.' );
		}

		// Tentukan ekstensi + MIME yang diizinkan untuk wp_handle_upload.
		$ext   = $is_pdf ? 'pdf' : ( ( 'image/png' === (string) ( $img['mime'] ?? '' ) ) ? 'png' : 'jpg' );
		$mimes = array();
		if ( $allowed_pdf ) { $mimes['pdf'] = 'application/pdf'; }
		if ( $allowed_image ) {
			$mimes['jpg|jpeg'] = 'image/jpeg';
			$mimes['png']      = 'image/png';
		}

		$slug      = sanitize_title( $nama );
		$id_suffix = wp_rand( 1000, 9999 );
		$file['name'] = sanitize_file_name( sprintf( 'reward-%s-%s-%d.%s', $slug, $cfg['label'] ? sanitize_title( $cfg['label'] ) : 'file', $id_suffix, $ext ) );

		$moved = wp_handle_upload(
			$file,
			array(
				'test_form' => false,
				'test_type' => true,
				'mimes'     => $mimes,
			)
		);
		if ( is_wp_error( $moved ) ) {
			return $moved;
		}

		$attachment_id = wp_insert_attachment(
			array(
				'post_mime_type' => (string) ( $moved['type'] ?? '' ),
				'post_title'     => $cfg['label'] . ' — ' . $nama,
				'post_content'   => '',
				'post_status'    => 'inherit',
			),
			$moved['file'],
			0
		);
		if ( is_wp_error( $attachment_id ) || ! $attachment_id ) {
			wp_delete_file( (string) ( $moved['file'] ?? '' ) );
			return new \WP_Error( 'upload_failed', 'Gagal menyimpan file ' . $cfg['label'] . '.' );
		}

		$meta = wp_generate_attachment_metadata( $attachment_id, (string) $moved['file'] );
		wp_update_attachment_metadata( $attachment_id, $meta );

		return (int) $attachment_id;
	}

	/* ── Simpan submission ── */

	/**
	 * Tentukan jenis_reward dari bagian yang terisi (frontend tidak lagi mengirim
	 * selector jenis). Prioritas: artikel → buku → HAKI → seminar.
	 */
	private function derive_jenis( array $params ): string {
		// Jenis = seksi pertama yang punya baris terisi (artikel → buku → HAKI →
		// seminar). Dipakai hanya sebagai label/filter admin.
		foreach ( itsi_reward_section_kinds() as $kind ) {
			$section = itsi_reward_section( $kind );
			foreach ( (array) ( $params[ $kind ] ?? array() ) as $row ) {
				foreach ( array_keys( (array) $section['text'] ) as $item_key ) {
					if ( '' !== trim( (string) ( $row[ $item_key ] ?? '' ) ) ) {
						return $kind;
					}
				}
			}
		}
		return '';
	}

	private function save_submission( array $params, array $uploads ): int|\WP_Error {
		$jenis = $this->derive_jenis( $params );

		// ── Baris per seksi: resolve kategori manual + tempel file per baris ──
		$section_items = array();
		foreach ( itsi_reward_sections() as $kind => $section ) {
			$tax   = (string) $section['taxonomy'];
			$items = array();

			foreach ( (array) ( $params[ $kind ] ?? array() ) as $i => $row ) {
				$item = array();

				// Teks baris.
				foreach ( array_keys( (array) $section['text'] ) as $item_key ) {
					$item[ $item_key ] = (string) ( $row[ $item_key ] ?? '' );
				}

				// Kategori: term id, atau nama baru yang diketik manual.
				$term_id  = (int) ( $row[ $tax . '_id' ] ?? 0 );
				$new_name = trim( (string) ( $row[ $tax . '_new' ] ?? '' ) );
				if ( $term_id <= 0 && '' !== $new_name ) {
					$term_id = $this->resolve_term_id( $new_name, $tax );
				}
				$item[ $tax . '_id' ] = $term_id;

				// File baris (multi) atau file flat klien lama (baris pertama).
				$row_uploads = is_array( $uploads[ $kind ][ $i ] ?? null ) ? $uploads[ $kind ][ $i ] : array();
				foreach ( (array) $section['files'] as $file_key ) {
					$item[ $file_key ] = $row_uploads[ $file_key ] ?? ( ! empty( $uploads[ $file_key ] ) ? $uploads[ $file_key ] : array() );
				}

				$items[] = $item;
			}

			$section_items[ $kind ] = $items;
		}

		$title = trim( 'Pengajuan Reward — ' . $params['nama_dosen'] );

		$post_id = wp_insert_post(
			array(
				'post_type'   => 'reward_jurnal',
				'post_status' => 'publish',
				'post_title'  => '' !== $title ? $title : 'Pengajuan Reward Jurnal',
			)
		);
		if ( is_wp_error( $post_id ) || ! $post_id ) {
			return is_wp_error( $post_id ) ? $post_id : new \WP_Error( 'save_failed', 'Gagal membuat data.' );
		}

		// Teks data diri (seksi ditangani itsi_reward_set_items).
		foreach ( array( 'nama_dosen', 'no_whatsapp' ) as $k ) {
			if ( '' !== (string) ( $params[ $k ] ?? '' ) ) {
				update_post_meta( $post_id, $k, (string) $params[ $k ] );
			}
		}
		update_post_meta( $post_id, 'jenis_reward', $jenis );
		update_post_meta( $post_id, '_status', 'submitted' );
		update_post_meta( $post_id, '_reg_no', 'RW' . current_time( 'YmdHis' ) );

		// Simpan tiap seksi: array multi-baris + sinkron meta datar baris pertama
		// (judul_buku, cover_depan_buku(_ids), …) dan seluruh kategori sebagai term.
		foreach ( $section_items as $kind => $items ) {
			itsi_reward_set_items( $kind, (int) $post_id, $items );
		}

		return (int) $post_id;
	}

	/**
	 * Resolve nama kategori baru menjadi term ID (idempotent: pakai term yang ada
	 * bila slug/nama sama, jangan duplikat).
	 */
	private function resolve_term_id( string $name, string $tax ): int {
		$name = trim( $name );
		if ( '' === $name ) {
			return 0;
		}

		$existing = get_term_by( 'name', $name, $tax );
		if ( $existing && ! is_wp_error( $existing ) ) {
			return (int) $existing->term_id;
		}

		$created = wp_insert_term( $name, $tax );
		if ( is_wp_error( $created ) ) {
			// Term_exists (race dalam satu request) → ambil term yang ada.
			$term_id = (int) ( $created->get_error_data()['term_id'] ?? 0 );
			if ( ! $term_id ) {
				$existing = get_term_by( 'name', $name, $tax );
				$term_id  = $existing && ! is_wp_error( $existing ) ? (int) $existing->term_id : 0;
			}
			return $term_id;
		}

		return (int) $created['term_id'];
	}

	private function send_admin_email( array $params, int $post_id ): void {
		$admin_email = get_option( 'lp2m_site_admin_email' ) ?: get_option( 'admin_email' );
		if ( ! $admin_email ) {
			return;
		}

		$jenis = $this->derive_jenis( $params );
		$lines = array(
			'Pengajuan Reward Jurnal baru telah masuk.',
			'',
			'Nama Dosen: ' . $params['nama_dosen'],
			'No. WhatsApp: ' . $params['no_whatsapp'],
			'Jenis Karya: ' . ( '' !== $jenis ? $jenis : '-' ),
		);
		// Rincian judul per seksi (semua baris, bukan hanya baris pertama).
		foreach ( itsi_reward_sections() as $kind => $section ) {
			$rows = is_array( $params[ $kind ] ?? null ) ? $params[ $kind ] : array();
			if ( empty( $rows ) ) {
				continue;
			}
			$titles = array();
			foreach ( $rows as $row ) {
				$title = '';
				foreach ( array_keys( (array) $section['text'] ) as $item_key ) {
					$value = trim( (string) ( $row[ $item_key ] ?? '' ) );
					if ( '' !== $value ) {
						$title = $value;
						break;
					}
				}
				if ( '' !== $title ) {
					$titles[] = $title;
				}
			}
			if ( empty( $titles ) ) {
				continue;
			}
			$lines[] = $section['label'] . ' (' . count( $titles ) . '):';
			foreach ( $titles as $n => $t ) {
				$lines[] = '  ' . ( $n + 1 ) . '. ' . $t;
			}
		}

		$lines[] = '';
		$lines[] = 'Lihat di admin: ' . admin_url( 'post.php?post=' . $post_id . '&action=edit' );

		wp_mail( $admin_email, '[LP2M] Pengajuan Reward Jurnal baru', implode( "\n", $lines ) );
	}
}

( new ITSI_LP2M_Reward_Receiver() )->init();