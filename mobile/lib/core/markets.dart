/// Countries a store can sell in, for channels that span countries. Codes match the API.
const kMarkets = <(String, String, String)>[
  ('sa', 'Saudi Arabia', 'السعودية'),
  ('ae', 'United Arab Emirates', 'الإمارات'),
  ('kw', 'Kuwait', 'الكويت'),
  ('qa', 'Qatar', 'قطر'),
  ('bh', 'Bahrain', 'البحرين'),
  ('om', 'Oman', 'عُمان'),
  ('eg', 'Egypt', 'مصر'),
  ('jo', 'Jordan', 'الأردن'),
  ('iq', 'Iraq', 'العراق'),
  ('ma', 'Morocco', 'المغرب'),
  ('tr', 'Türkiye', 'تركيا'),
  ('de', 'Germany', 'ألمانيا'),
  ('gb', 'United Kingdom', 'المملكة المتحدة'),
  ('us', 'United States', 'الولايات المتحدة'),
];

/// Platforms whose one account can sell in several countries, so the country must be chosen.
const kNeedsMarket = {'noon', 'trendyol'};
