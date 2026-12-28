// Jumlah dan tarif berasal dari SKU. Server menghitung ulang total di bawah kunci harga saat debit.
export default function orderForm(products, sku, balance, previous, maxPrice, social) {
    return {
        products,
        sku,
        q: '',
        sent: false,
        confirming: false,
        units: previous ? String(previous) : '',
        extra: '',
        init() {
            this.$watch('sku', () => {
                this.extra = '';
                this.units = '';
                if (this.confirming) this.$refs.confirmation.close();
            });
        },
        get chosen() {
            return this.products.find((product) => product.sku === this.sku);
        },
        get inputMeta() {
            return this.chosen ?? this.products[0] ?? {};
        },
        get zone() {
            return this.products.some((product) => product.needs_zone);
        },
        get field() {
            return this.chosen?.extra_data;
        },
        get quantity() {
            if (this.field?.one_line_per_unit) {
                return this.extra.split(/[\n\r\v\f\u0085\u2028\u2029]/).filter((line) => line.trim()).length;
            }
            return /^[1-9]\d{0,9}$/.test(this.units) ? Number(this.units) : 0;
        },
        get total() {
            const item = this.chosen;
            if (!item) return null;
            if (!item.price_unit) return item.price;
            if (this.quantity < item.min_qty || this.quantity > item.max_qty) return null;
            // Perkalian dapat melampaui Number.MAX_SAFE_INTEGER walaupun hasil akhirnya masih valid.
            const amount = (BigInt(item.price) * BigInt(this.quantity) + 999n) / 1000n;
            return amount <= BigInt(maxPrice) ? Number(amount) : null;
        },
        get problem() {
            const item = this.chosen;
            if (!item?.price_unit) return '';
            if (this.quantity < item.min_qty || this.quantity > item.max_qty) {
                const unit = this.field?.one_line_per_unit ? 'baris' : 'unit';
                return `Isi ${this.format(item.min_qty)} sampai ${this.format(item.max_qty)} ${unit}.`;
            }
            if (this.total === null) return 'Total melebihi batas transaksi. Kurangi jumlah pesanan.';
            if (!this.field) return '';
            if (!this.extra.trim()) return `Lengkapi ${this.field.label.toLowerCase()}.`;
            if (this.field.type === 'answer_number' && !/^[1-9]\d{0,2}$/.test(this.extra.trim()))
                return 'Isi nomor pilihan 1 sampai 999.';
            if (this.field.type === 'media' && !/^https?:\/\/\S+$/i.test(this.extra.trim()))
                return 'Isi tautan lengkap yang diawali https://.';
            return '';
        },
        format(value) {
            return value.toLocaleString('id-ID');
        },
        get canPay() {
            return (
                !this.sent &&
                this.chosen?.status === 'active' &&
                !this.problem &&
                this.total > 0 &&
                this.total <= balance
            );
        },
        get action() {
            if (this.sent) return 'Mengirim pesanan…';
            if (!this.chosen) return social ? 'Pilih layanan' : 'Pilih nominal';
            if (this.chosen.status !== 'active') return 'Belum dapat dipesan';
            if (this.problem) return 'Lengkapi pesanan';
            if (this.total > balance) return 'Saldo tidak cukup';
            return 'Periksa pesanan Rp' + this.format(this.total);
        },
        reviewOrder() {
            if (!this.canPay || this.confirming) return;
            this.confirming = true;
            this.$refs.confirmation.showModal();
        },
        submitConfirmed() {
            if (!this.canPay || !this.confirming || !this.$refs.confirmation.open || !this.$refs.form.reportValidity())
                return;
            this.sent = true;
            this.$refs.form.submit();
        },
    };
}
