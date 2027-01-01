// Awalan 0851 dipakai bersama by.U dan Telkomsel. Jangan putuskan operatornya tanpa pilihan pembeli.
const prefixes = {
    telkomsel: ['0811', '0812', '0813', '0821', '0822', '0823', '0852', '0853'],
    indosat: ['0814', '0815', '0816', '0855', '0856', '0857', '0858'],
    xl: ['0817', '0818', '0819', '0859', '0877', '0878', '0879'],
    axis: ['0831', '0832', '0833', '0838'],
    tri: ['0895', '0896', '0897', '0898', '0899'],
    smartfren: ['0881', '0882', '0883', '0884', '0885', '0886', '0887', '0888', '0889'],
};

export function operatorOf(value) {
    const number = value.replace(/[\s()-]/g, '').replace(/^(?:\+?62|0062)/, '0');
    return Object.keys(prefixes).find((name) => prefixes[name].includes(number.slice(0, 4))) ?? null;
}
