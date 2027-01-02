# Changelog

All notable changes to **YS CART WC 匯入** (`ys-cart-woocommerce-import`) are documented here.

The format follows [Keep a Changelog](https://keepachangelog.com/) and the project
uses semantic-ish `MAJOR.MINOR.PATCH` versioning while pre-1.0.

## [0.9.2] - 2027-01-03

要新站 YS CART 3.0.7 以上的只有優惠券匯入與會員的累積消費、訂單數、會員等級；核心比較舊時這兩項只記在報告，其他照常匯入。
優惠券不用換舊站的版本：0.9.1 匯出的優惠券套件直接能匯入。會員的累積消費、訂單數與會員等級
要在舊站也裝這一版、重新匯出客戶才帶得過來；用 0.9.1 或更早匯出的客戶套件照樣能匯入，報告寫這些沒有帶。

新站的匯入順序：會員 → 商品 → 用外掛補商品設定的先補好 → 訂單 → 優惠券 → 訂閱。

### Added

- 匯入優惠券：匯入頁多了「優惠券」。固定金額、百分比、免運照舊站建立；不折錢也不免運的代碼建成「只記錄代碼」。
  同一張再匯一次是更新同一張。
- 使用次數與每人用過幾次一起帶，再匯一次是改成舊站的數字，不累加；套件比上次匯入的舊時不改。用過的新券先停用、次數寫好才啟用。
- 用到新站沒有的條件（例如限定 Email、特價品不能用、自動套用），或指定的商品、分類對不到的，建成停用，報告每張寫明原因。
- 舊站設定「不可和其他優惠券一起用」的照常啟用：新站一張訂單只能用一張優惠券，效果相同；報告每張寫一句，折扣活動照樣會一起折。
- 勾了免運的券在新站是每一種運送方式都免運費，舊站要看「免費運送」方式開放給哪些地區；報告列出這些券，請看過。
- 限制每人使用次數的券在新站要先登入會員才能用，舊站的訪客不登入也能用；有匯到這種券時報告列出。
- 「忽略已匯入」不動已經匯入過的內容，只更新使用次數；「覆蓋已匯入」照舊站寫，報告列出蓋掉新站改過的哪些欄位。
- 報告另列：在新站刪掉、沒有建回來的券，這份套件裡沒有、但新站還開著的舊券，對不到會員的使用次數。報告不寫代碼與 Email。
- 新站的 YS CART 比 3.0.7 舊時，報告寫「優惠券要 YS CART 3.0.7 以上才能匯入，這次沒有匯入。」，其他種類照常匯。
- 會員的累積消費與訂單數：客戶匯出帶 WooCommerce 算的累積消費（已付款狀態的訂單，不扣退款）與訂單數，不用設定。
  匯入交給核心的會員等級匯入，新站的累積取舊站的累積和匯入的舊訂單兩者較大的，不重複計算；不寄信、不發升級禮與購物金。
- 會員等級與到期日：匯入頁「進階設定」可以填舊站存會員等級、等級到期日的 meta key（WP-CLI 用 `tier_meta_keys`、
  `tier_expiry_meta_keys`，只有客戶匯出用；另有 filter `ys_wc_import_member_tier_meta_keys`、
  `ys_wc_import_member_tier_expiry_meta_keys`），沒有內建的 key。到期日收 `Y-m-d`、`Y-m-d H:i:s`、`Ymd` 與 Unix 時間（秒或毫秒）。
  新站要有同名（或同代號）、啟用中的等級；新站手動改過、已經升級、續約或降級過的等級不改，永久等級不寫到期日，報告列出舊站會員編號。
- 「忽略已匯入」只補還沒帶到的：還沒帶過累積的整筆帶；累積帶過、等級還沒帶到的（第一次對不到等級等）只補等級與到期日，
  其他資料不動；兩樣都帶到了不再寫，報告列為已帶過。報告叫店家補好等級後用「忽略已匯入」再匯一次。
- 同一個 Email 從兩個舊站各匯一次時，累積消費與訂單數不相加，留先匯的那一站的，等級也是；先匯的那一站沒有帶過的，才用後匯的補上。
- 報告：帶進累積時寫一句「舊站的訂單數或累積消費大於 0 的，在新站不算首購」；這次帶入的等級在提醒天數內到期、
  還沒達到續約門檻的會員另列一張（「會員等級即將到期」信開著時網站的每日排程會寄），今天就到期的也另列。
  報告不寫等級名稱、金額與日期。
- 核心比 3.0.7 舊或會員欄位還沒補好時只記在報告，不擋會員匯入；之後用「忽略已匯入」再匯一次會員就補上。
- 首期還沒滿一期就要扣下一次的訂閱：匯入報告寫三類各幾筆（和開始日差不到 1 分鐘、不到 1 天、1 天以上），清單點開看是哪幾筆與時間，
  「只檢查，不寫入」也有；YS CART 訂閱詳情頁的「放行」上方與 `subscription-release` 問之前，寫舊站與新站的下次扣款時間，
  以及照新站訂閱設定的「續約訂單產生時機」與「自動扣款延遲」哪時候扣款。
- 匯入頁最下面多了「錯誤紀錄」：最近 20 筆下載備份與還原的錯誤，寫時間、哪一張資料表、什麼原因與錯誤碼。
  只顯示外掛自己寫的內容；較早版本留下的資料庫原文不顯示。

### Changed

- 後台匯入頁重做：一頁照順序往下做（選資料 → 檢查 → 備份 → 開始匯入 → 結果），不用先選精靈或手動模式；做過的步驟收起來留一行結果。
  原本兩種模式能做的都在：訂單狀態、匯入設定、訂閱的只檢查、匯入報告、工作紀錄、執行下一批、檔案存放位置、備份與還原。
- 上傳套件可以一次選多個檔案，自動分辨是哪一種資料並排好順序。
- 網站已經匯入過另一個來源的資料時，匯入頁跳出視窗問要不要另外匯入這個來源：按「另外匯入」就繼續，按「取消」留在原頁、
  選好的檔案還在。之前只有紅字，在畫面上沒有辦法繼續。按過「另外匯入」的來源之後再匯不會再問；那個匯入工作按了取消的話會再問一次。
  訂閱按「只檢查，不寫入」時不問，檢查結果會寫正式匯入時會先問。
- 匯出檔不能放在網站讀得到的位置，檢查更完整。
- 訂閱匯入報告：每天、每月、每年扣款的訂閱不能匯入時，寫是哪一張訂閱、多久扣款一次、為什麼、可以怎麼做；之前只有代碼。
  能匯入的範圍沒有變（每 1～52 週扣款一次的），README 最前面也寫了。
- 匯入報告每一列都寫中文：訂閱、信用卡、訂單與商品的原因代碼換成為什麼與下一步，匯入摘要句尾的代碼拿掉；之前訂閱與信用卡多半只有英文代碼。
  CSV 的「代碼」欄留著原本的代碼給技術人員對照，原因記在細節裡的也接在後面。認不得的代碼寫「原因代碼 xxx，請把這一句交給技術人員」。資料表存的代碼沒有改，
  較早匯入的報告打開也是中文。訂閱被匯入閘門拒絕、整批停下時，畫面那一句也不再寫代碼。
- 新站沒有回報結果的（取消訂閱、移到垃圾桶、續約運費、溫層、商品寫入），報告與畫面寫「新站沒有回報……」和要到哪一頁看。
- 客戶打包完，工作紀錄寫明沒有打包的幾筆是哪一種帳號（例如能管理網站或商店的帳號，不搬到新站）與舊站會員編號，
  每種最多列 30 個，不寫姓名與 Email；之前只有「已處理」與「成功」兩個不同的數字。哪些帳號不打包沒有變。
- 訂單狀態一個都沒勾時會停下來說明，不會當成全部匯入。
- 還原的確認字改成輸入「還原」兩個字。
- 有沒有裝 YS CART，頁面都用同一份樣式。
- 中途關掉頁面再回來接著匯入時，還沒開始的資料照樣用先前選好的匯入設定。
- 備份下載或還原失敗時，紅字直接寫哪一張資料表、什麼原因（例如資料庫的空間滿了、有重複的資料）與錯誤碼，不用另外去翻紀錄。
- 備份檔超過主機上傳上限時，還原會寫檔案太大與上限是多少；之前寫成「請選擇要還原的 SQL 備份檔」。
- SQL 備份還原失敗時，WordPress 自己拒絕送出、沒有 MySQL 錯誤號的句子，外掛錯誤紀錄改寫 WordPress 給的那句固定說明
  與那一句要寫的資料表（本站前綴的真表名），不寫句子與資料內容。之前這種失敗記成「資料庫回報錯誤」，卻沒有錯誤碼與資料表可查。

### Fixed

- 訂閱：舊站把下次扣款日改早、首期還沒滿一期就要扣下一次的，放行後照舊站的日期扣這一期，只扣一次。之前這一期不扣款，日期被往後改到開始日加一期。
  離開始日不到 1 天的例外：新站的下次扣款日最早只能排在開始日滿 1 天，改成開始日加 1 天，會比舊站晚。
  首期訂單沒有寫好時不放行，寫明原因。之前的版本匯入、還沒放行的，再匯一次或直接放行就會補好；已經放行、日期已經往後改的不會自動改回。
- 訂閱詳情頁按「放行」時讀不到這筆訂閱的資料，就不放行，請店家重新整理再按一次。
- YS CART 剛更新完、訂閱資料表還在補欄位時匯入訂閱：先停下、一筆都不建立，寫等幾分鐘再匯一次。之前第一筆會建了又取消、移到垃圾桶，再匯也補不回來。
  新站沒有把匯入編號記下來的那一筆留在匯入閘門，再匯一次就接著用；之前也會移到垃圾桶。已經移到垃圾桶的，報告寫明再匯一次不會重新建立。
- 訂閱：匯入到一半、留在匯入閘門的那一筆，再匯一次之前按「放行」會擋下，並寫要先做什麼；匯入和放行剛好同時進行時，已經放行的訂閱不會再被改下次扣款日，報告寫這筆已放行、這次沒有改；
  舊站和新站的下次扣款日不同的，寫出兩個日期請店家核對，並算進有問題的筆數。
- 商品沒有價格、價格讀不懂或小於 0，以及沒有補上訂閱方案、溫層的那幾列，叫店家用「覆蓋已匯入」再匯一次時，同時寫明已經開賣的網站不要這樣做：
  所有商品的庫存會改回舊站的數字。匯入摘要裡叫店家用「覆蓋已匯入」再匯商品的清單（沒有價格、沒有分類資料、選項改名等），也都寫這一句。
- 永久連結用「一般」格式的網站，匯出套件與 SQL 備份按「下載」會正常下載；之前出現找不到網頁（404）。
- 按「執行下一批」失敗，或同一個工作正在別的視窗、背景執行時，提示寫發生了什麼與下一步；之前一律寫這一批完成了。
  提示沒有代碼、類別名與程式位置；打包失敗的工作也有「錯誤」可以看、可以下載。
- 工作失敗時，匯入報告那一列改寫店家做得到的下一步（再匯一次或再打包一次；還是失敗，下載 CSV 交給技術人員）。錯誤碼、資料表與程式位置移到 CSV 的「代碼」欄。
- 溫層沒有寫好而停下時，畫面與報告寫「請按「執行下一批」」，不再寫指令；指令只在 WP-CLI 的輸出出現。
- 工作紀錄與匯入報告的信用卡寫「已存的信用卡」「信用卡」，之前寫成 `payment_tokens`、`payment_token`。
- 用 WP-CLI 匯入信用卡後，工作紀錄寫實際的張數（建了、沿用、擋下幾張），之前一律是「已處理 0 筆、成功 0 筆」。
  更新前留下的舊紀錄不會改。
- 網站沒有設定時區時，工作紀錄、錯誤紀錄與報告 CSV 的時間寫台灣時間，之前寫的是 UTC，少 8 小時；有設定時區的網站照網站的時間，沒有變。
  工作紀錄的時間前面加上「更新於」。
- 匯入設定只顯示這次要匯的資料用得到的欄位與說明；之前每一種的都顯示出來。
- 同一個新站匯入第二個來源時，和第一個來源碰在一起的資料分開：
  - 貨號或網址代稱和另一個來源的商品相同時另外建一件，相同的那一項後面加來源記號；之前會接到另一個來源的商品，
    用「覆蓋已匯入」時整件換成後匯的。報告列出改了哪些商品。
  - 同一個 Email 的會員，後匯的來源只補空白的資料；之前用「覆蓋已匯入」時，名稱、電話、地址會換成後匯的。報告列出這些會員。
  - 沒有 Email 的訂單，兩個來源各自建訪客會員；之前舊站訂單編號相同時，兩張訂單會接到同一位會員。

## [0.9.1] - 2026-12-31

舊站要裝這一版、重新匯出商品、訂單與訂閱，下面商品、訂單與訂閱的新內容才帶得過來（訂單品項的圖片是新站匯入時補的，
舊的訂單套件也會補）。用 0.9.0 匯出的套件照樣能匯入，照 0.9.0 的規則（商品狀態不變、不送排序、新站已經「隱藏」的商品
不會被改回上架、不帶希望配達時段與訂閱備註）。

新站的匯入順序：會員 → 商品 → 用外掛補商品設定的先補好 → 訂單。

### Added

- 商品的目錄可見度：舊站「隱藏」的上架商品，新站匯成「隱藏」（不列在商店、分類與搜尋，有連結照樣能買）。
  「只在商店」「只在搜尋結果」新站沒有這種設定，照上架匯入，報告列出舊站編號。
- 商品排序：舊站的排序數字寫進新站商品的「排序」；舊站是負數的匯成 0，報告列出。新站商店頁預設是最新上架的在前，
  要照舊站的順序，商品列表改用精選排序（`[ys_ec_products orderby="featured"]`，或網址加 `?ys_ec_orderby=featured`）。
- 「覆蓋已匯入」時，店家在新站改過的狀態與排序保留，報告列出。
- 舊網址：報告列出在舊站換過網址的商品（新站商品編號、舊代稱、現在的代稱）。舊網址不會自動轉到新網址，請在轉址外掛自己加。
- 訂閱：匯出帶舊站已付的期數（首期訂單與續約訂單中，處理中與已完成的張數），新站的「最少付款期數」（YS CART 3.0.7 起）
  會把它算進去。較早版本匯出的訂閱，新站照之前一樣不限期數。
- 會員用「更新」匯入時，新站原本有內容、這次換成舊站內容的會員，報告列出舊站會員編號與欄位名稱（不寫內容）。
- 台灣地址只讀得到縣市、鄉鎮讀不到的訂單、會員、訂閱，報告各列一句舊站編號（標題「鄉鎮讀不到」）。
- 訂單品項的圖片：對得到新站商品的品項帶那件商品的主圖網址（規格有圖先用規格的），對不到的留空、不猜。
  再匯一次時已經有圖的不蓋掉：「覆蓋已匯入」重建品項時照舊留著，「忽略已匯入」只補空著的。
  之前匯入、品項沒有圖的訂單，用任一種模式再匯一次訂單就會補上。報告的欄位摘要以品項計。
- 希望配達時段（黑貓宅配）：訂單與訂閱匯出照實帶結帳的「可收貨時間」兩個欄位與黑貓外掛的代碼；匯入時顧客明確選 13 時前或
  14～18 時的用顧客選的，其他用黑貓外掛的代碼，都沒有就不帶；經新站黑貓外掛的公開方法寫入（訂閱寫訂閱自己的，續約照它）。
  沒裝黑貓外掛、版本太舊或資料表還沒升級時只記在報告，不擋匯入。再匯一次時新站改過的不動；訂單「忽略已匯入」只補沒有的，
  訂閱已放行的只補沒有的。黑貓外掛能只讀一筆自己的時段時用它比對。
- 訂閱自己的顧客備註：匯出帶 Woo 訂閱的顧客備註（不拿訂單的代替），匯入在訂閱建好、進匯入閘門後經核心 3.0.7 的訂閱備註寫入。
  核心比較舊或欄位沒補好時只記在報告；超過 500 字不帶、不截短，報告列出舊站訂閱編號。再匯一次時之前沒帶成的補上，
  還在閘門、新站沒改過的跟著舊站，新站改過、清掉或已放行的不動；上次寫到一半中斷的，再匯一次會認出來。對應表只記雜湊，不存原文。
- 舊站續約單的記號：訂單匯出帶是不是 Woo 訂閱的續約單，匯入在新站訂單的 `payment_detail` 寫 `import_renewal: true`
  （給分潤外掛不算業績用，之後核心辨認舊續約單也用它）；已匯入過的單兩種模式再匯一次都補上。不寫核心的續約記號
  （付款明細的類型、帳期鍵、訂閱編號），核心不會把這些舊單當成要扣款或重試的續約單。0.9.0 匯出的訂單套件補不了，要用這一版重新匯出。

### Changed

- 沒有任何規格在用的商品選項不帶進新站（帶過去會在商品頁顯示成缺貨），報告列出商品與那幾個選項。
- 用指令 `wp ys-wc-import job-run` 跑匯入工作時，網站的背景排程不接同一個工作；指令停下後最多 10 分鐘，網站排程才接手剩下的批次。
- 內建 YS Plugin Hub Client 2.0.12：外掛市集更新失敗時會顯示失敗與原因；翻譯檔的佔位符寫壞時，安裝、更新、啟用的結果照樣顯示；
  PHP 8.6 不會再為常數名稱記過時警告。
- PHP 8.6 不會再為本外掛自己的常數名稱記過時警告；後台與 REST 的網址不變。

### Fixed

- 台灣地址鄉鎮欄空白時，不再拿縣市補鄉鎮：縣市放進縣市欄，鄉鎮市區從地址開頭找，找不到就留空並列進報告。
  縣市後面半形或全形括號裡的英文認得（例如「台南市（Tainan City）」）；「縣市（鄉鎮市區）」拆到兩欄。
- 訂單的收件地址有縣市或鄉鎮任一格時，不再拿帳單地址的縣市、鄉鎮來補。
- 收件人只有縣市的訂閱，之前不送收件資料；現在照樣送（鄉鎮市區留空），並列進「鄉鎮讀不到」。
- 「覆蓋已匯入」的報告不再把新站沒改過的規格選項（MySQL 8 的網站）和試用天數（0 與空白）列成「新站改過」。
- 手動模式的工作列表每 15 秒更新時，不再把打開的匯入報告收起來。
- 網站有 Action Scheduler（裝了 WooCommerce 或其他帶它的外掛）時，背景跑完一批排不進下一批，匯入頁關掉就停在那裡；
  有一個匯入工作排著時，再建的工作也排不進背景。現在每個工作各排各的，匯入頁關掉照樣跑完。
  更新前已經停住的工作，到手動模式按一次「執行下一批」就會接著跑。
- 備份裡有中文時無法還原，已修正；0.9.0 下載的備份檔用這一版可以還原。
  原因是有些資料表的欄位用了兩種字元集，WordPress 把它當成只能放英數字，只要有一列中文，整份備份就被拒絕還原
  （原本的資料表不會變動）。現在還原寫進暫存表時不做這項檢查（備份的簽章與連線字元集照樣先檢查），還原結束就恢復。
- 還原途中資料庫斷線、又被 WordPress 自動接回時，之前會照樣換上少了幾列的資料表並顯示成功；現在不換、原本的資料表不變，
  畫面請店家再還原一次。
- 下載備份時有資料表的結構或內容讀不出來，之前會少掉那張表或那幾列、照樣存成完整的備份；下載途中資料庫斷線又自動接回時，
  備份也會漏掉資料。現在這幾種情況都停止下載並顯示備份不完整，讀不出來的是哪一張資料表記在外掛的錯誤紀錄。

## [0.9.0] - 2026-12-25

The old site must run this version and export products again: packages from
0.8.0 or earlier have no categories, and their global attributes still use slugs.

0.8.0 and 0.7.17 were never released; their changes ship in this version and
are listed under "From 0.8.0" below.

Once the new site sells, do not import products again with "覆蓋已匯入": stock,
variation stock included, goes back to the old site's numbers.

### Added

- Product export writes `product_categories.jsonl` (listed in the manifest as
  `product_categories`), parents first: name, slug as stored, parent and
  ancestors, description, image, order, and the Rank Math search title and
  description when Rank Math is active. WooCommerce's own category is left out:
  still named 未分類 or Uncategorized and either the default one or with the slug
  `uncategorized`. A default category the store renamed to use it, and a real
  category made the default one, are exported with their products.
- Product rows carry `category_ids`, `primary_category_id` (Rank Math, only when
  it is one of the product's categories), `renamed_options` and `tag_names`.
  Tags are not migrated; the import report lists the tag names, how many there
  are and how many products have tags (`product_tags_not_moved`, `product_tags`).
- Product import runs a categories stage before products: match by the import
  map, then by slug, otherwise create. A category the new site already has with
  the same slug is only linked and never changed. Categories the import created
  keep fields the store changed on overwrite (`category_fields` record).
  Categories the store deleted are not rebuilt. Slugs that are not as stored,
  too long or held by a deleted category are not created. A missing parent falls
  back to the nearest imported ancestor. Search titles with Rank Math variables
  or over 70 characters are not imported. All of these are listed in the report.
- Products get their categories plus every parent of them on the new site.
  Categories the store set on a product imported before this version are kept.
  The primary category is kept in the import record for later.
- Report lists: `variant_split_shared_stock`, `variant_split_subscription`,
  `variant_split_stock_kept` and `variant_split_left_in_skip` (top of the report;
  the split lists count items, one per product and stock), `categories_not_in_package`,
  `categories_unreadable`, `variant_expand_skipped`, `variant_expand_no_options`,
  `product_options_renamed`, `product_attributes_old_package` and the category lists.
- Customer import lists members whose email changed on the old site since the
  last import (`customer_email_changed`, old member numbers only): the new site
  gets another account for the new email and the earlier one is left as it is.

### Changed

- Global attributes are exported by attribute name and option name; slugs are
  kept aside (`taxonomy`, `option_slugs`, `attribute_slugs`). Variations are keyed
  by attribute name with option names, so each matches an option on the new site.
  Both kinds of attribute are looked up by `sanitize_title()` of the attribute
  name, as WooCommerce keys variations, so global attributes with a non-Latin slug
  match too. Two options or two attributes with the same name get a suffix; the
  report asks to rename them on the old site and export again.
- A variation set to "any" is split into one variation per option (up to 100
  combinations). Combinations another variation names are not built twice:
  enabled variations take them first (explicit ones before "any" ones, in the
  old site's order), disabled ones only what is left. Every
  piece is `<id>|<16-character hash of its options>` (`expanded_from` holds the
  id, `source_sku` the SKU). On import the first piece without a map of its own
  takes over the map of the old id (orders and subscriptions find it; a variation
  an earlier version imported as "any" is reused, with its field record) and gets
  the SKU; the others get an empty SKU. A piece with a row of its own takes the
  old id back only when the old id points to that row. Old orders and
  subscriptions found by the old id get that first piece, not the option the
  customer chose. When an "any" variation is listed before an explicit one, the
  old shop sold the "any" one and the new site sells the explicit one. A
  variation not split because an option list is empty is listed apart from one
  over 100 combinations (`expand_reason`).
- Pieces that share one stock are imported with stock 0: active for a regular
  product (the store fills the stock in on the product page), inactive for a
  subscription product (stock 0 would hold renewals; the report explains how to
  turn them on with the new site's product file). The variant record marks them
  `split`; later imports never write their stock or active state and list the
  stock the old site shares now.
- When a product's options are kept on overwrite, its variations' options and
  names are kept as well.
- Category descriptions are stored as plain text, as the new site's category
  form stores them. A categories file that cannot be read gets its own report
  line. Report list items over 80 characters are cut to 79 and "…" instead of
  being dropped.
- The import card and the wizard steps for members, products and orders say in
  grey text what each mode does with data imported before, and that a second
  import needs "覆蓋已匯入". The products note no longer says stock always
  follows the old site.

### Fixed

- Skip mode no longer writes variations the new site already has: their row,
  field record, map and digital files stay as they are (stock, price, options,
  active state), and the variation counts as imported. Variations the new site
  does not have yet are still added. A variation an earlier version imported as
  "any" that this package splits is left as it is, none of its pieces is built,
  and it is listed (`variant_split_left_in_skip`). The report says how to split
  it: with overwrite before the new site sells; once it sells, with "only create
  the missing variations" on the product page, since overwrite puts every
  product's stock back to the old site's numbers. This was in 0.7.16 as well.
- Skip mode does not build again a variation the store deleted on the new site
  when the product was imported before this version (no field record) and still
  has other variations, imported before or made by the store; it is listed as
  deleted on the new site. A product with none of its variations left gets them
  all built; overwrite builds them as before.
- The overwrite notes for products on the import card and the wizard say not to
  overwrite products once the new site sells.

### Tests

- A product without a price on the old site whose price the store filled in
  but left a draft stays a draft on the next overwrite.
- New `product-export-categories.php` and `product-import-categories.php`.
- Three mutants that only matched CRLF checkouts now match either line ending.
- Tests for: the Core answering "not sure" in the categories stage (the job
  stops), the pending record before a category write, exactly 100 combinations,
  variation names kept with kept options, categories only reordered, a password
  kept for an account with dashboard rights after an interrupted write or created
  by an order import.
- Tests for: skip mode with an imported variation and with an earlier "any"
  variation, a renamed default category, WooCommerce's own category when another
  one is the default, two "any" attributes where only the second has no options,
  an "any" variation deleted on the new site, an account deleted on the new site
  and made again with the same email, an old-id map that does not say which
  piece took it, and variations deleted on the new site for products imported
  before this version, in skip and overwrite mode.

### From 0.8.0 (never released on its own)

0.7.17 was never released either; its changes are part of these.

#### Security

- Store export packages and uploaded packages in a private root chosen by
  `YSCwciPrivateStorage`: the `YS_CWCI_PRIVATE_DIR` constant when set (no other
  location is used if it is unusable), otherwise `ys-cwci-private` beside the
  WordPress root, otherwise an unguessable `ys-cart-wc-import-<32 hex>` folder in
  uploads only after a probe proves it is unreadable. When none qualifies,
  package writes stop with `ys_cwci_storage_blocked`; there is no fallback to the
  public uploads folder.
- The outside-webroot location is rejected for multisite subsites,
  subdirectory installs, paths inside ABSPATH or DOCUMENT_ROOT, a parent folder
  that holds `index.php`, `index.html`, `index.htm`, `wp-load.php` or
  `wp-blog-header.php`, a parent folder that holds another WordPress install,
  and a folder whose `.ys-cwci-owner` marker does not match this site's
  HMAC-SHA256 signature (realpath of ABSPATH and the `home` option, keyed by the
  auth salt).
- The uploads probe writes a canary in the protected folder and a control file
  in the uploads root and fetches both from the site. The folder counts as
  protected only when the canary returns 401/403/404 and the control file
  returns 2xx with the expected token in the same probe. Probes run only from
  the admin storage endpoints and the hourly maintenance event, never from
  ordinary reads or writes. A probe that finds the folder readable deletes the
  packages in it.
- SQL backups are no longer written to the server. `GET /backups/download`
  streams a dump straight to the browser (nonce required on GET), and
  `POST /backups/restore` restores an uploaded `.sql` after the `RESTORE`
  confirmation. Restore reads only the PHP upload temp file, deletes it in all
  cases, and rejects files without the managed header or without the completion
  marker. The pre-restore server-side backup is removed.
- Backup download and restore share one permission: `manage_options` on a single
  site, super admin on multisite. Core admin delegation does not apply to these
  two routes, and both require the REST nonce.
- Backups are signed. Each dump ends with `-- ys-cwci-sig: v2 <hex>`, an
  HMAC-SHA256 over every byte before that line. The HMAC key is the hex
  HMAC-SHA256 of `ys-cwci-sig:v2` under a random 64-hex
  `ys_cwci_backup_hmac_key` option created on activation (not derived from the
  auth salt), so the version is part of the signature. Restore rejects files
  without a signature or with a signature that does not match, so backups
  downloaded from 0.7.x and files from other sites are no longer accepted; use
  the host's database tool for those. Files signed `v1` came from 0.8.0 test
  builds made before the `%` placeholder fix (see Fixed); they are rejected with
  a plain message asking for a new download, and a `v1` file with its label edited to `v2`
  fails the signature check. The signature line is checked before the key
  option is read. The restore tool is
  for rolling this site back before a migration, not for moving data to another
  site. The key row, the restore lock row and the storage state rows (probe
  results, uploads slot, recorded document roots, legacy-done marker, migration
  lock) are left out of every dump, also in subsite `options` tables. On restore
  their current values are written into the staging `options` table before the
  swap, so the swap carries them in one step, and the object cache is flushed
  after the swap.
- Restore checks every statement against an allowlist before running any of
  them: only `SET FOREIGN_KEY_CHECKS=0/1`, `DROP TABLE IF EXISTS`,
  `CREATE TABLE` and `INSERT INTO … VALUES` with this site's table prefix are
  accepted, with no comments, variables, qualified names, subqueries, file or
  engine options outside a short list. One failing statement rejects the whole
  file before anything runs. Restore also refuses to run when the session
  `sql_mode` contains `NO_BACKSLASH_ESCAPES`, or when `character_set_client` or
  `character_set_connection` is not `utf8`, `utf8mb3`, `utf8mb4`, `latin1`,
  `ascii` or `binary` (in charsets such as big5 or gbk a backslash byte can be
  the second half of a character, so the byte-level check and the server would
  read a string differently). Download is refused with a plain message for the
  same reason when `character_set_client`, `character_set_connection` or
  `character_set_results` is not in that list, before anything is written, since
  such a backup could not be restored. In `CREATE TABLE`, a backtick name followed by a
  parenthesis is accepted only as an index or referenced table name, or as an
  index prefix length inside a key column list, so stored functions cannot be
  called from generated columns, defaults or checks.
- Tables of another WordPress site in the same database whose prefix starts
  with this site's prefix (for example `wp_shop_` next to `wp_`, detected by its
  own `options` table holding a `siteurl` row) are left out of dumps and skipped
  on restore, with a notice in the restore result. Subsite tables
  (`<prefix><n>_`) of a multisite main site are kept. This also affected 0.7.x.
  The other site's prefix must end with an underscore, so a table such as
  `wp_poptions` no longer hides `wp_posts` and `wp_postmeta`. When the other
  site's prefix would also cover one of this site's core tables (the WordPress
  core tables and the tables `$wpdb` lists, such as WooCommerce's),
  download and restore are refused with a plain message before anything is
  written, because the two sites' tables cannot be told apart. When a dump
  leaves out another site, its header has one comment line with each excluded
  prefix and its table count, for example
  `-- Excluded other-site prefixes: wp_shop_ (3 tables)`; table names and contents
  are not listed. The line is covered by the signature.
- Dumps run inside `START TRANSACTION WITH CONSISTENT SNAPSHOT` (REPEATABLE READ)
  and read each table ordered by its primary key. Views are skipped. Restore
  writes into staging tables first and swaps them in with one `RENAME TABLE`;
  on any failure the staging tables are dropped and the original tables are
  unchanged. Foreign key and CHECK constraints are added back after the swap.
  Restore is refused when a table outside the backup has a foreign key to a table
  in it, and only one restore runs at a time (lock expires after two hours).
  Leftover staging tables from an interrupted restore are dropped on the next
  restore. Restore calls `set_time_limit(0)` and `ignore_user_abort(true)` before
  the first database query and reads the upload in chunks instead of loading it
  into memory.
- A failed restore writes one sentence to the plugin error log, followed only by
  the error codes (MySQL error number, SQLSTATE), table and column names, and for
  unexpected errors the exception class and file:line; the original error text
  is not stored. The admin screen gets a plain message.
- REST responses no longer contain server paths. Upload returns `package_ref`
  (32 hex) and the manifest; job list and job detail drop `file_path` (also from
  `options_json`) and add `package_ref` and `package_available`. Import,
  direct and order-status requests take `package_ref`; the legacy `file_path`
  field is still accepted for one version.
- `Permission::safePackagePath()` now accepts only `<32 hex>.zip` directly
  inside the private root's `packages` or `incoming` folder, plus zip files in
  the 0.7.x folder during migration.
- Export package ids are always server-generated 32 hex values; the
  client-supplied `package_id` and the `job-<id>` fallback are no longer used.
- `YS_CWCI_PRIVATE_DIR` is now a parent folder: the private root is
  `<constant>/ys-cwci-private`, and nothing else in the parent is written or
  removed. The constant must point at an existing folder. It is rejected when it
  equals or contains ABSPATH, `wp-content`, the uploads folder or a document root
  (`override_unsafe_location`). An existing `ys-cwci-private` that is not empty
  and has no matching marker (`*_not_dedicated`), is a symlink (`*_symlink`), or
  is owned by another account than the PHP process (`*_owner_uid`, where POSIX is
  available) is not taken over; the same checks apply to the outside-webroot
  location. The owner marker is written with `fopen(..., 'x')`, so two sites
  cannot both claim one folder. Missing parent folders are not created.
- The uploads probe treats a control URL on another host than the protected URL
  (for example uploads served from a CDN) as unknown and sends no request.
- When the location depends on a probe (the uploads folder, or a constant inside
  the web-reachable area), the hourly event probes again on every run; other
  locations are re-probed once a day.
- Document roots seen in web requests are stored (up to four) and also checked
  from WP-CLI and system cron, where `DOCUMENT_ROOT` is empty.
- Export jobs record the private root they started with; a job whose root
  changes before it finishes fails instead of packaging a partial export.
- Removing a private root deletes only the guard files this plugin wrote (same
  content) and the marker; a root that still holds other files is left in place.

#### Added

- The birthday on an order is kept in the order's source row as well
  (`source_meta.birthday`, `Y-m-d`, beside `coupon_codes`), guest orders
  included; until now it only filled the member's empty birthday. It is kept
  as given: the year is not checked or changed (a date after today or before
  1900 is kept). A value that is not an existing date is not kept, and an order
  without one has no such key; a rerun replaces it with the newest export. The
  summary counts orders per reason (`order_source_birthday`), never the date.
  Deleting the order deletes the whole source row. The birthday gift rule is
  unchanged.
- Re-importing products with "覆蓋已匯入" keeps the fields changed on the new
  site. Each write records a hash of every written field per product and per
  variation (map entities `product_fields` and `variant_fields`, hashes only).
  A field whose current value matches its hash takes the old site's value; one
  that differs keeps the new site's value and its old hash, and the report lists
  which products and variations kept which fields, never their content. Both
  sides are normalized the way the product form saves them (description
  clean-up, title and SKU spacing, line endings, option and gallery encoding,
  prices to the store's decimals, a blank weight, size or sale price as 0).
  Stock always comes from the old site. The name and slug, required by the core,
  are sent as they are now when kept. A product in the trash stays there; a
  product without a price is still forced to draft. Only disabling a variation
  on the new site counts as a change. What is about to be written is recorded
  before the core write, so an interrupted write is not taken for a change.
  Products imported before this version have no hashes: the first re-import
  overwrites them as before with one report line (`no_record`) and records the
  hashes. A product matched by SKU without a map entry is overwritten as before.
  The import card and the wizard's products step say that the first overwrite
  of products imported before this version writes everything from the old site.
- The price and the sale price are kept together: when one was changed on the
  new site, neither is overwritten and the report lists both.
- The options of a variable or subscription product (its attribute rows:
  names, values and their order, display type, swatch colours, image URLs) are
  compared as one field, `axes` ("規格選項"), normalized the way the product
  form saves them. Changed on the new site, they are kept as a whole: the import
  sends no attribute rows, does not clear descriptive attributes, and options
  the store added (and the variations using them) stay selectable. When the old
  site has an option the kept ones lack, the product is listed
  (`product_axes_new_options`); that option is not added. Simple products are
  not compared, because the product form clears their attribute rows on save;
  when the store changed a simple product's type on the new site, its type is
  kept and its attribute rows are left alone too.
- A variation deleted on the new site is not rebuilt: its map entry exists, its
  row is gone, and its record (which now also stores the YS product) names the
  current parent. It is listed (`variant_deleted_on_site`) and is not an error,
  in either import mode. A variation without such a record (imported before this
  version) or whose product was deleted and imported again is built as before.
- A simple product without a price on the old site whose price the store set
  above 0 (or changed before the old site lost its price) keeps that price and
  its current status, and is not listed as without a price.
- A variation's record is written only after the connection check, so a
  variation lost with the connection while its map row was written is built
  again next time instead of being taken for one deleted on the new site.
- A value that the previous unfinished write left on the new site is recorded
  as the import's own before the next write, so two unfinished imports in a row
  are not taken for a change.
- Member birthdays that make the customer younger than 10 (`too_young`; one
  named constant, `YSCwciMigrationFields::MIN_BIRTHDAY_AGE`) are not written to
  the member: counted on the order day in the site time zone for a birthday on
  an order, on the import day for the member record. The age changes on the
  birthday itself; someone born on 29 February turns ten on 1 March of a common
  year. Birthdays after today (`date_future`) are not written, as before. The
  order source row keeps the date as given. A member who already has a birthday
  counts as kept and is not listed. The others are listed in one list at the end
  of the report ("有 N 位顧客在舊站填的生日，算起來下單時未滿 10 歲…"), never with
  the name or date: the customer import by old member number, the order import
  by person (new site customer number, `birthday_young_order`), so a guest with
  several orders counts once; a customer filled from another order in the same
  import is taken off the list. This year's birthday gift is marked handled only
  for members whose birthday is written. A date before 1900 has its own reason (`date_too_early`);
  `date_invalid` now means a date that does not exist.
- The order export also reads the T-Cat tracking number of the Taiwan shipping
  plugin (`_wpbr_tcat_tracking_number`) and carries the carrier
  (`tracking_carrier`: `tcat`). Supported tracking number fields, in order:
  `_tracking_number`, `_wpbr_tcat_tracking_number`, then the first entry of
  WooCommerce Shipment Tracking (`_wc_shipment_tracking_items`). When
  `_tracking_number` and the T-Cat number differ, `_tracking_number` is used and
  the other number is carried (`tracking_conflict`): the import keeps it in the
  order source row (`tracking_number_other`) and lists the order. A T-Cat number
  that is not 12 digits is written as it is and listed. The import writes the
  number on the order only: no shipment is created, no mail is sent and the
  order status does not change. The carrier is kept in the order source row
  (`tracking_carrier`).
- `subscription-release` adds a line to the list it prints before asking:
  subscriptions whose next payment date has not come yet but falls within the
  days the core creates renewal orders ahead (`sub_renewal_days_before`), which
  the next hourly run after release also renews, with their count, the total
  per currency and when the charge follows (`sub_charge_days_after`: at once,
  some days later, or, on a core 3.0.6 or later with neither setting saved,
  anchored to the next payment date). The settings are read the way the core's
  scheduler reads them. When those settings cannot be read, one sentence
  asks the operator to check the subscription settings first. The question
  counts both lines. The list only reads. Manual renewals in that line are
  counted apart: an order to pay is created, no card is charged.
- After following an old site date that was moved earlier and is more than one
  period behind, the sync note says the periods behind are not collected, the
  new site charges from the next cycle date, and the earlier periods should be
  checked on the old site.
- The import report shows one readable sentence per row (reason codes
  explained, details as name and value, no JSON), pages of 200 rows, and a
  "download CSV" button for the whole report (UTF-8 with BOM, up to 50,000
  rows, spreadsheet formulas neutralised). Neither the screen nor the CSV shows
  customer names, phones, addresses or emails. REST: `errors?page=<n>` returns
  `{rows, total, page, pages, per_page}` (without `page` the old first-200 list,
  each row now with `text`); `errors-csv` returns `{filename, csv, rows}`; both
  need the admin permission.
- E-invoices from the Amego plugin (`_wpbr_amego_ei_*`) are exported and imported
  like Giveme ones, with one mapping table for both plugins: Amego member
  carriers (the customer's e-mail, kept as stored), mobile barcodes and citizen
  certificates; `invoice_time` is the issued time. The issue type is read first,
  so a default donation code left on a personal or company order is not a
  donation. A donation code keeps its digits (3 to 7); a donation code, mobile
  barcode or citizen certificate that does not fit becomes a plain personal
  invoice, listed per order (`invoice_choice_changed`). Status values the
  table does not know are listed per order and not guessed.
- Orders whose invoice failed on the old site are imported as they were, with
  the core's "issued on the invoice platform" mark, so the new site does not
  issue them automatically or list them as missing an invoice. The report only
  counts them.
- Two summary lines: invoice status on the old site (issued, voided, void
  failed, not issued, failed, unknown) and how each invoice is issued (member
  carrier, mobile barcode, citizen certificate, donation, company, personal).
- Subscriptions carry their own invoice choice. With YS CART core 3.0.6 or
  later it is sent with the delivery details, so renewals use it; with an
  older core the report lists the fields that differ from the first order.

- Source fingerprint guard (`YSCwciSourceGuard`): when the target site already
  holds import records under another source fingerprint (map rows, or import
  jobs that wrote rows), a new import job is not created (`409`,
  `ys_cwci_source_fingerprint_conflict`) and a job already created stops before
  its first batch and is marked failed. The message names both fingerprints by
  their first 12 characters, counts the records, and says the second sync must be
  exported before the old site's address changes. An import job without a
  fingerprint (`source_fingerprint_missing`) or with unreadable record tables
  (`source_records_unreadable`) stops the same way. The job option
  `allow_other_source` (every import entity) lets a deliberate import from
  another source go on.
- README: the move is split into a test import (the old site keeps trading,
  subscriptions stay) and the final sync on switch-over day, exported while the
  old site's address is unchanged.
- README: what "overwrite imported" does in the second import (final sync), as
  the code does it: customers are updated (the password follows the old site
  while the new site still has the one the import wrote), orders are overwritten (the status follows the old site while it
  is still the one the import wrote, otherwise `status_kept`), products are
  updated; "skip imported" only backfills.
- Orders carry their coupon codes (`coupon_codes`) and the Woo order attribution
  `utm_source` and `utm_campaign` (`attribution`). The import keeps them in the
  order's source row (`source_meta`: `coupon_codes`, `utm_source`,
  `utm_campaign`) as extra data only: amounts, coupon usage and commissions are
  not touched. Every import mode refreshes them from the newer export.
- Coupon export (`coupons.jsonl`, export only): published coupons that have not
  expired (the same check WooCommerce applies), except the codes listed in the
  `exclude_codes` export option; of several coupons with one code only the one
  `wc_get_coupon_id_by_code()` returns. Every coupon left out gets a report line
  `coupon_skipped:<reason>` with its id (`not_published`, `expired`,
  `excluded_by_option`, `duplicate_code_not_applied` with `applied_coupon_id`).
  Each coupon carries the WooCommerce conditions, the per-person usage
  (`used_by`: member ids with their email, guest emails, counts), the automatic
  and silent apply flags (`_wjecf_is_auto_coupon`, `_wjecf_apply_silently`,
  `wc_sc_auto_apply_coupon`, or the `auto_apply_ids` export option),
  `attribution_only` for NT$0 codes without free shipping, other plugins' meta
  (no WooCommerce fields, edit locks or secret-looking keys) and a `conditions`
  list. The import page has an "export coupons" button and a field for the
  codes to leave out. A coupon import job is refused
  (`ys_cwci_coupon_import_pending`, 409) until the YS CART core offers coupon
  creation and usage interfaces.
- WP-CLI export: `wp ys-wc-import export <customers|products|orders|subscriptions|coupons>
  [--options=<json>]` creates the export job with the same method as the export
  buttons (options filtered, package id made by the server) and runs every batch
  through the job runner in that process, so the files, manifest and source
  fingerprint are the same as an export from the import page. It prints the job,
  package id, package file, source fingerprint and counts; a batch held by the
  site schedule is waited for (up to two minutes). The command does not queue
  batches on the site schedule: an interrupted export stays where it stopped and
  is not continued in the background; running the command again makes a new job
  and a new complete package. Between batches only the in-memory part of the object cache
  is emptied (a shared cache such as Redis is not flushed), so a long export does
  not keep every row it has read in memory.
- `token-export --token-ids=<ids>`: seals only the given saved cards (comma-separated
  token ids), whether or not a subscription uses them; subscriptions are not read.
  Ids are trimmed and repeated ids counted once (and listed); an empty value, an
  empty item or an id that is not a positive whole number stops the command and
  says which. A card that does not exist, belongs to another payment method, is not
  a credit card or has no stored token stops the export with every such card
  named, and no file is written. The output lists each sealed card's id, old
  customer number, brand and last four digits. Without the option the output and
  the package are unchanged.
- `--password-stdin` for `token-key-create` and `token-import`: the passphrase is
  the first line of standard input (line end dropped; asked once). A value given
  to the option, a terminal as standard input or nothing on standard input stops
  the command; empty, short and wrong passphrases follow the same rules as the
  prompt. The passphrase is never read from an option value or an environment
  variable.
- README: the order numbers and the removal of test data before the final sync.
  Imported orders keep `WC-<old number>`; the core numbers new orders `EC` + date
  + daily sequence, so new orders and test orders never take an imported number.
  Test orders go to the trash and are deleted permanently, then test members are
  deleted with the account deletion setting on purge (set back afterwards).
- Subscription cutover: the subscription export carries each fee line's total and
  tax (`fees`, no fee name). A fee line whose total and tax are both 0 is skipped
  and the row is flagged `zero_fee_skipped` (`zero_fee_count`); any other fee
  (not 0, negative, unreadable, a line count that does not match `fees_count`,
  or an older package with a count only) still blocks with `fees_present`.
- Subscription cutover: an initial order with no payment evidence no longer
  blocks when a renewal order of the same subscription was paid. The row is
  imported and flagged `initial_order_unpaid_renewal_paid` (`paid_renewal_count`);
  without a paid renewal it still blocks with `initial_order_unpaid`.
- Subscription cutover: a next payment date that has passed is handled the way
  standard subscriptions do, without collecting missed periods. At most one
  period behind keeps the date (`next_payment_past`; the next hourly run charges
  that one period). More than one period behind at import is moved to the first
  cycle date after the import time, worked out as the core works out the next
  period (`next_payment_rolled`); the map keeps `source_next_payment_date`,
  `next_payment_rule`, `billing_period` and `billing_interval`. At release a date
  that has fallen more than one period behind is refused with
  `next_payment_overdue_periods` and the next cycle date; the core release check
  (the detail page button) blocks it the same way. The period comes from the
  core subscription row, then from the map; with neither the release goes on.
- Each report row carries `notes`, one sentence per item the shop should know
  (the skipped fee lines, the unpaid initial order, the moved date). Flags follow
  the result in a fixed order: `source_on_hold`,
  `initial_order_unpaid_renewal_paid`, `zero_fee_skipped`, `next_payment_rolled`.
- Fixed renewal shipping (core 3.0.6 `YSSubscriptionRenewalShipping`): right after
  the delivery details bind (bound or not), every held subscription gets the Woo shipping as
  its fixed renewal shipping through `set_fixed()` with the same import ref
  (whole amounts as integer strings, `0` for free shipping). The report line ends
  with `:renewal_shipping_fixed(<total>)` or
  `:renewal_shipping_not_fixed(<code>)` (an error; the row stays held), the map
  keeps `renewal_shipping_fixed`, and the field summary counts it. A skip-mode
  rerun sends it again only when it was not fixed or the Woo shipping changed,
  and only while the subscription is still in the import gate.
  A core without the class imports as before; the row's `notes` say the renewal
  shipping is not fixed.
- `subscription-release` and the core release check compare the shipping the
  renewal will charge (`effective()`, or the `renewal_shipping_effective` fact)
  with the Woo shipping. Each release line says how a passed date is handled,
  the date moved at import, and the renewal shipping lock (fixed amount, not
  fixed, or a core that cannot fix it); the result carries `schedule` and
  `renewal_shipping`.
- Subscription reruns first ask the core whether the row is still in the import
  gate (`YSSubscriptionImportGate::is_held()`, or the same conditions on an older
  core). A released row gets nothing sent (no binding, no fixed renewal shipping,
  no date) and reports `existing:released_kept`; a row in the core trash reports
  `existing:in_trash`; a missing or unreadable row sends nothing and is an error
  (`existing:core_missing`, `existing:core_unreadable`). A row released between
  that check and the fixed renewal shipping (the core answers
  `renewal_shipping_fixed_import_released`) is reported `released_kept` too, is
  not an error and is not retried.
- Subscription reruns keep held rows in step with the fresh export of the old
  site. Cancelled or expired at the source: the held row goes to
  the core subscription trash and the map records `discarded`
  (`existing:source_ended_trashed`; a row already in the trash is recorded the
  same way). Pending-cancel at the source (the customer can still undo it there)
  stays held and is blocked (`existing:source_pending_cancel`). A map row marked
  `discarded` whose source is active or on hold again is reported
  (`existing:source_live_again`, an error) and left alone: a trashed subscription
  cannot return to the import gate. A source now on hold adds `:source_on_hold`
  with `source_status` and `unpaid_renewal_count`, and the map warnings follow
  it. A next payment date that moved at the source
  (periods charged there since the first import): the core row and the map take
  the source date and the fresh renewal list (`:next_payment_synced`), so the
  release does not charge a period the old site already charged. A source date
  more than one period behind, a date changed on the new site, a core that does
  not take the date, a missing date, an unknown period or an unknown status are
  not written; the map records `source_sync` and both release paths refuse with
  the same reason until a later rerun finds the row in step.
- The core release check reads the billing period from the core subscription
  row first and from the map only when the row cannot be read, as
  `subscription-release` does.
- The subscription export includes pending-cancel, cancelled and expired
  subscriptions by default, with the source id and status only, and the package
  manifest lists the statuses it holds (`subscription_statuses`). Ended
  subscriptions the target site never had are not imported and are only counted
  in the field summary.
- When a subscription package has been read to the end, held subscriptions of
  the same source that are not in it are reported one by one and count as
  errors; a real import blocks them (`existing:source_not_in_package`, both
  release paths refuse), a dry run lists them
  (`existing:would_block:source_not_in_package`). Released ones are reported and
  kept. A package that holds only some statuses skips this check and says so
  (`not_in_package_check_skipped`).
- Subscription package times: each map row records the export time of the
  package that last wrote it (`package_created_at`), and the time of the last
  package imported from each source is kept in the
  `ys_wc_import_subscription_package_times` option. An older package changes no
  imported subscription and reports `existing:package_older` (an error), also in
  a dry run; creating an import job from one shows a warning.
- A package older than the last one imported from the same source creates or
  adopts no subscription the new site lacks (it may be cancelled, expired or
  deleted in the newer package): `blocked:package_older`, an error, also in a
  dry run.
- `subscription-release --accept-shipping-diff` records the renewal shipping
  confirmation before it checks the next payment date. A subscription more than
  one period behind is still refused, the line says the confirmation was
  recorded, and after the date is changed on the subscription page its release
  there no longer asks for the shipping confirmation.
- Map writes are checked: an insert or update that fails throws
  `map_write_failed`. A new order is rolled back and reported; an order found
  through its source row reports `order_map_write_failed` and goes on; a card
  mapping that fails is blocked (`blocked:map_write_failed`); a token package
  whose cards were all mapped but whose package record failed ends partial
  (`package_map_write_failed`); customers and products report `map_write_failed`.
- README: cutover-day steps (stop renewals, export, import, release on the same
  day) with the report fields to check at each step, passed next payment dates,
  the fixed renewal shipping, the skip-mode rerun that binds subscriptions once a
  later shipping plugin is live, the old gateway kept for imported renewals, and
  the data this version does not carry.
- Package lifecycle: the working folder is deleted once the zip is written; an
  import job's package is deleted when the job completes, fails or is
  cancelled; a failed or cancelled export removes its working folder and partial
  zip; packages and working folders older than 24 hours are deleted hourly
  (`ys_cwci_package_ttl` filter, in seconds), except those referenced by pending
  or running jobs updated within that time. Temporary migration files are
  removed after one hour.
- Deactivating the plugin deletes every file this plugin created in the private
  roots whose owner marker matches, including export packages not yet downloaded
  within their 24 hours and the files of running jobs, plus this plugin's files
  in the 0.7.x folder; it also clears the maintenance event. Download packages
  you want to keep before deactivating. `uninstall.php` does the same and deletes
  the storage options, the backup signing key and the locks, so backups
  downloaded before uninstalling can no longer be restored with this tool.
  Network deactivation and uninstall on multisite process every site.
- Without WP-Cron, opening the storage status or the plugin admin page also
  deletes expired packages.
- Deleting files on the server does not clear CDN caches or hosting platform
  snapshots that may still hold copies of the 0.7.x public files; clear those in
  the CDN and hosting panels.
- 0.7.x folder migration (`wp-content/uploads/ys-cart-wc-import/`): `.sql` and
  `.sql.tmp` files are deleted, working files are deleted, zip files older than
  24 hours are deleted, newer zip files are copied into the private root,
  verified by SHA-256 before and after rename, and the source is removed; job
  rows pointing at a moved file are updated. Unknown files are left in place.
  The stored result has counts only. When the private root is unavailable, zip
  files not referenced by a pending or running job are deleted even within 24
  hours; referenced ones stay in place and the admin page shows their count and
  size with a "delete all" action. Once the 0.7.x folder is empty, packages in
  the old location are no longer accepted. The admin-side migration runs only for
  users with `manage_options`, never in `admin-ajax.php`, under a five-minute
  lock, and moves at most 20 files or runs at most 20 seconds per request; the
  hourly event finishes the rest.
- Admin "檔案存放位置" card with plain-language status, reasons when blocked,
  a re-check button and the legacy-file purge action
  (`GET /storage/status`, `POST /storage/recheck`, `POST /storage/legacy-purge`).
  Responses contain codes and counts only.
- Subscription migration from WooCommerce Subscriptions (entity `subscriptions`).
  Export writes `subscriptions.jsonl` with listed fields only: status, period,
  interval, schedule dates in UTC, the line item, shipping lines, totals, fee and
  coupon counts, sign-up fee, billing and shipping addresses, the initial order
  id with a paid flag, each renewal order's id, creation time, status and paid
  flag, the payment method and the id of the saved card used for renewals. Order
  and item meta and payment plugin data are not exported. Statuses default to
  active, on-hold and pending.
- Subscription import writes one row per subscription with
  `YSSubscription::create()`. Only weekly subscriptions (interval 1 to 52) with
  one line item and no trial, sign-up fee, fees, discounts or tax are imported;
  other rows are blocked with reason codes. Active and on-hold subscriptions are
  imported paused (`suspended`, `paused`, paused since the import time) and need
  a next payment date (`next_payment_missing` otherwise). Pending and other
  statuses are not imported. Woo keeps subscription dates in GMT and the core
  works in site time, so start, next payment and end dates are converted from
  GMT (UTC) to the site time zone at import; the core, the map row and the
  release all use the converted date, and a next payment date is compared with
  the import time only after the conversion.
  Renewal orders are numbered by creation time and kept in the map row.
- Subscription import requires YS CART core 3.0.6 or later and its import gate
  (`YSSubscriptionImportGate`). Each subscription the import creates or adopts is
  handed to `hold()` right after `YSSubscription::create()`: it stays paused,
  is never charged or cancelled automatically, and the customer cannot resume
  it. On an older core the whole subscription import (dry runs included) is
  refused before any row is read; the job fails with a message naming core
  3.0.6. Subscriptions whose source status is on-hold, with or without unpaid
  renewals, are held the same way and reported with `source_on_hold` added to the
  result (for example `created:source_on_hold`) so the store decides whether to
  release them. The pause time written with a new subscription is its create
  time, stamped at the write and never a date from the source site. A refused
  hold is reported as `hold_rejected:<code>` with the core's message and facts,
  and counts as an error. A subscription created by that same request is
  moved to the subscription trash through the core trash service (which also
  cancels it; its orders are left alone) and is not mapped, so the customer
  cannot resume it; when the trash refuses, the report says `not_trashed` with
  the reason. Adopted or already mapped subscriptions are never trashed; after
  the refusal the import reads the subscription again, and one that is already in
  the trash is reported as `already_in_trash` and the stop message says it was
  left alone (a rerun of the same package adopts a trashed row again). Either
  way the batch stops for a manual check; "Run next batch" or `wp ys-wc-import
  job-run <id>` continues with the next row. The map row keeps the gate state,
  the import reference and the next payment date in site time.
- A release the core reports as `import_gate_already_released` (another request
  released it with the same date) counts as released.
- `wp ys-wc-import subscription-release <id>...` releases imported subscriptions
  through the gate's `release()` only, sending the import reference and the next
  payment date stored at import. The core keeps that date and refuses when it
  was changed meanwhile; a date that has passed is charged on the next hourly
  renewal run. The command asks once before releasing (`--yes` skips it), prints
  one line per subscription with the core's code and message, and fails when
  any subscription was not released.
- Subscription import reruns never overwrite: a mapped subscription is reported
  as `existing`, and a subscription the core already holds for the same initial
  order, product and variant is adopted into the map. The `dry_run` option checks
  every row without writing the subscription table or the map; a dry-run import
  job keeps its package until the 24-hour cleanup. The `gateway_map` option maps
  WooCommerce payment method ids to YS CART ones (`cwtpfw` maps to
  `ys_ec_tappay_credit` by default). Each row gets one job report line with a
  result code and a summary without addresses, email or tokens; a card appears
  only as its last four digits. A core subscription that another source
  subscription already maps to is not adopted again: the row is reported as
  `blocked:duplicate_initial_item` with the source id of the earlier one
  (`duplicate_of`).
- Order import option `cancel_unpaid_history` (off by default) for orders whose
  mapped status would allow paying again (`pending`, `offline_payment`,
  `failed`, `timeout`). Only orders whose source status is `pending` or
  `failed` and that have no payment evidence are imported as `cancelled`.
  Payment evidence is a transaction id, a paid time, or a stored payment
  response that carries a trade id (export sends only a yes/no flag,
  `payment.gateway_reference`, read for the supported TapPay gateway; it covers
  3-D Secure orders whose callback never arrived). Orders with evidence, orders
  whose source status is `on-hold`, and orders with any other source status
  (custom statuses, which the status map falls back to `pending`) are imported
  as `abnormal`, a status the core does not offer for repay, so the store can
  reconcile them before anything else happens; the job report gets a
  `review:payment_evidence`, `review:on_hold` or `review:unconfirmed_status`
  line. Every such order gets an order note stating the source status and what
  was done; the note never contains the transaction id itself. The source
  status, the mapped status, the evidence found, the action and the reason are
  stored in `payment_detail.import_unpaid_history`.
- Variable subscription products (`variable-subscription`) are exported and
  imported as YS CART `subscription` products whose variants are the plans. Each
  variant carries the billing period (day, week, month and year map to daily,
  weekly, monthly and yearly), the interval, trial days (only day and week
  trials are converted) and the recurring price as its price. The product gets
  the period and interval only when every variant has the same ones. Sign-up
  fees, fixed lengths, month or year trials and unknown periods are reported
  per variant as `variant_terms:<codes>`. Product and variant records now also
  carry the subscription terms and the shipping class slug.
- Simple subscription products (`subscription`, without variations) are
  exported and imported as YS CART `subscription` products with one plan. A
  YS CART subscription product is sold through its plans, so the export adds a
  plan row to `product_variants.jsonl`:
  - Its source id and parent id are the product id; Woo products and variations
    share post ids, so it cannot collide with a real variation.
  - It has the keys of a variation row and nothing else. Prices, stock, size,
    download settings and the subscription terms come from the product; it has
    no SKU, image or files of its own (the core uses the product's), and its
    shipping class is the product's, as the parent class.
  - It is named after the period: 每日, 每週, 每月 or 每年, or for example
    `每 3 個月` when the interval is more than 1; an unknown period gives 訂閱.
    The product row's attributes are replaced by this one `方案` axis. The
    product's own attributes are not carried, because every axis of a YS CART
    subscription product is a choice the customer must make and the plan has
    only this one.
  - On import the plan follows the product for shipping and downloads (both
    variant overrides are left empty). Order and subscription items without a
    variation are bound to the plan of their product when it has one; items of
    other products get no variant, as before.
  - A subscription whose item has no variation and finds no plan is not created
    when the YS CART product sells only through variants (`subscription` or
    `variable`), or when the product cannot be read back; the report says
    `blocked:variant_missing`. Which types sell only through variants is asked
    of the Core (`YSProduct::is_variant_managed_type()`); a Core without that
    method falls back to `subscription` and `variable`. Other product types
    still get a subscription without a variant. Orders are not blocked.
  - In skip mode a plan row imported before is not overwritten, and a plan is
    attached only to a subscription product that has no variants yet (one this
    import created). An existing product that skip mode left alone gets no plan;
    the row is reported as `plan_not_attached` and counted as failed. Real
    variations are written in skip mode as before.
- Product import option `temperature_layer_map` maps shipping class slugs to
  temperature layer keys (`default` or `mtl_*`). The layers are written through
  the multi-temperature add-on's layer assignment service
  (`ys_mt_layer_assignment_service`), after each product or variation has been
  committed and never inside the import transaction:
  - Simple products get a product layer from their own shipping class
    (`assign_product`).
  - Variable and variable-subscription products get one layer per variation
    (`assign_variants`, one variation per call): the variation's own shipping
    class, or the parent's when the variation has none. They get no product
    layer.
  - A class missing from the map is reported as `temperature_unmapped` and never
    replaced by the parent's layer or `default`.
  - Report codes: `temperature_assigned:<layer>`,
    `temperature_rejected:<layer>:<reason>` (for example `inactive_layer`,
    `invalid_layer` or `product_type_mismatch`), `temperature_pending:<layer>`
    with `pending_reason` `no_service`, `unavailable` or `skipped`, and
    `temperature_failed:<layer>`.
  - Skip mode leaves the layer of existing products and variations alone;
    products and variations created by the run get one.
  - When the service answers `commit_unproven`, the batch stops after that row
    with status `temperature_retry_required`, the report gets
    `temperature_unproven:<layer>` with the next step, and no further batch is
    scheduled. The service refuses further calls in the same PHP process, so the
    next batch must run in a new process (「執行下一批」 or
    `wp ys-wc-import job-run <job>`). It first sends the same product, variation
    and layer again, then goes on with the next rows; if the result is still
    unproven it stops again without importing more rows.
  - A callable registered on `ys_wc_import_temperature_assigner` still takes
    over, with its earlier behaviour: product layers only, and variations on
    another layer reported as `temperature_conflict`.
- `wp ys-wc-import job-run <job>` runs the next batch of a job, like 「執行下一批」
  on the import page. On `temperature_retry_required` it exits with an error that
  says to run the same command again.
- Import jobs and `token-import` block all mail while they run (`pre_wp_mail` at
  the last priority, removed afterwards even on errors); a job that blocked mail
  gets a `mail_blocked:<count>` report line, also when the batch fails part way.
  `token-import` writes the same line to its job.
- Admin page: 「匯出訂閱」 button, 「訂閱」 import entity with a 「只檢查，不寫入」
  (dry run) option, the 「整理歷史未付款訂單」 option for order imports and the
  shipping class to temperature layer field for product imports. Each option is
  shown only for its entity. The wizard is unchanged.
- The admin page (export card and subscription import options), the README and
  the output of `token-export` and `token-import --dry-run` say to stop
  automatic renewals on the source site before the export and keep them stopped
  until the subscriptions are released on the new site, so one period is not
  charged on both sites. The README and the admin page give the switch-over
  order: stop renewals and void renewal orders customers can still pay at an ATM or
  convenience store, then export, reconcile, import (subscriptions are held by the import gate), release, verify.
  Reconciling comes before the import: a period the source site already charged
  is moved to the next period on the source site and exported again.
  Renewals are stopped without changing subscription statuses: the README and the
  export card give the steps to cancel the pending `woocommerce_scheduled_subscription_payment`
  actions under WooCommerce → Status → Scheduled Actions (and to cancel again after
  a date is changed, since Subscriptions schedules a new one). The export keeps
  each subscription's own status, so `source_on_hold` marks only subscriptions that were already on hold.
- Saved-card migration through WP-CLI: `wp ys-wc-import token-key-create`,
  `token-export` and `token-import`. The target site creates an X25519 key file
  protected by a passphrase (PBKDF2-SHA256 with 600,000 iterations and
  secretbox). `token-export` requires `--recipient-fingerprint` (received
  through another channel than the public key) and stops before reading any
  card when the public key does not match it. The source site seals only the
  cards picked by the exported
  subscriptions with `crypto_box` for that key, using a new sender key for each
  package; every row is bound to the package header, its position and the row
  count. The target site checks the sender fingerprint received through another
  channel, opens the package in memory and hands each card to the payment
  plugin's mapper registered on the `ys_wc_import_token_mappers` filter. The map
  stores no token; it keeps the card id with the last four digits, expiry and
  brand.
- The card picked for each subscription follows the source payment plugin: the
  card recorded on the initial order, then the customer's default card, then the
  customer's oldest card.
- The token commands read passphrases from hidden prompts, write key and package
  files only outside the WordPress folder, never overwrite an existing file and
  create files with mode 0600. Output and job reports contain counts,
  fingerprints, hashes and reason codes only. `token-import` refuses to run
  unless `YS_ECOMMERCE_ENCRYPTION_KEY` is defined. A package is marked imported
  once every row is mapped and cannot be imported again; when some rows were
  blocked, running the same package again skips the rows already mapped.
  `--dry-run` checks without writing.
- `token-import` reads a mapper's `note` (for example TapPay's `default_kept`: the
  card was saved but the customer's own default card on the new site was kept).
  The row result becomes `created:default_kept` or `would_create:default_kept`
  and the row keeps the note; a note that is not a short lowercase code is
  recorded as `mapper_note_invalid`. The report ends with a line counting blocked
  cards by reason code (`blocked_by_reason:card_key_missing=2,user_missing=1`) and
  one counting notes (`notes:default_kept=1`), and the command prints the same
  counts (`Blocked <code>: <n>`, `Note <note>: <n>`). The `card_key_missing` count
  is the number of customers to ask to save their card again.
- `token-import` passes the source site named in the package header to the mapper
  as `package_source_fingerprint` (the sha256 of the source site's home URL that
  `token-export` writes, the same value as the migration package's
  `source.site_url_hash`). A header without it adds no key; a fingerprint given
  with `--source-fingerprint` is not passed on. When the mapper blocks cards with
  `card_package_source_missing`, the command says to export the card package
  again.
- Customer export carries the WordPress password hash (`user_pass`). Customer
  import writes it as is only for accounts the import creates: phpass and
  bcrypt on any WordPress, `$wp$2y$` and argon2 only when the new site runs
  WordPress 6.8 or later. Accounts that already exist keep their password; other
  formats are not written (`unsupported_format`). The hash is never written to a
  report, map, job cursor or log.
- The password is written as soon as the account exists. When a customer fails
  halfway, or an order import created the account first, the next customer import
  from the same source site writes it, as long as nobody changed the password
  since (`changed_after_import`). Accounts created by 0.7.x or by another source
  site's import are left alone (`created_by_older_import`,
  `created_by_other_source`).
- Birthdays: export reads the first filled meta key from the keys given on the
  export card, a built-in list and the `ys_wc_import_birthday_meta_keys` filter.
  Customer and order import fill only an empty member birthday through the
  core's conditional write, in skip mode too, where the other fields of an
  existing member stay as they are. The gift for filling in a birthday is not
  issued.
- Birthday gifts: by default the import writes the birthday but does not cause
  this year's birthday gift to be sent. It asks the core
  (`YSCustomer::mark_birthday_gift_handled()`) to mark this year in site time as
  handled and writes the birthday only when the mark succeeds; otherwise that
  member's birthday is not written (`gift_mark_failed`) and a skip-mode import
  tries again. When the core has no such mark and birthday gifts are on, the
  birthday is not written (`gift_mark_unsupported`). The import option
  `issue_birthday_gift` (customers and orders) leaves the gift to the store's
  schedule. The note under that option shows the one case that applies to the
  site's core.
- Pickup stores: order and subscription export carry the store id, name and
  address (built-in layouts plus the `ys_wc_import_pickup_store_layouts`
  filter). Order import writes a valid store into the order's three store
  columns; skip mode fills only an empty store. Invalid stores are reported as
  `pickup_store_unmapped` with a reason code and the layout name.
- Line option snapshots: the `ys_wc_import_line_options` filter lets the site
  turn a Woo item's meta into a YS CART option snapshot. The answer is checked
  and frozen by the core's own rules and stored in the order item meta; refused
  answers are reported as `line_options_rejected`. Subscription item meta is
  exported only for keys listed with `ys_wc_import_subscription_item_meta_keys`.
- Subscription import option `shipping_method_map` (Woo method, optionally with
  its instance id, to a YS CART shipping method id). Subscription export carries
  a `recipient` (name, phone, address, falling back to billing). Each row's
  report and map entry carry the method, store and recipient check as codes only.
- Subscription delivery details: after the hold, a subscription whose product
  ships (by the core's fulfillment classifier) is bound through the core's
  `YSSubscriptionImportGate::bind_fulfillment()` with the same import ref, the
  mapped shipping method, the recipient and the pickup store. The report line
  shows the renewal shipping the core works out next to the Woo one
  (`fulfillment_bound(shipping …, woo …)`). Rows that cannot be sent
  (`shipping_method_*`, `pickup_store_invalid`, `recipient_*`) or that the core
  refuses stay in the gate, count as errors without stopping the batch and are
  reported as `fulfillment_not_bound(<code>)`. A skip-mode import binds them
  again with the stored import ref. A core without the bind keeps the earlier
  behaviour and the field summary says so (`core_bind_missing`); a product that
  does not ship is still counted as `not_needed` when the core can classify it.
  An unreadable renewal shipping comparison is counted as `core_total_unknown`
  or `woo_total_unknown`.
- `subscription-release` refuses a subscription whose product ships while the
  core still has it on the legacy delivery contract (`fulfillment_missing`),
  because its renewals would create no order; `fulfillment_unknown` when that
  cannot be read. The refusal names the last bind result and how to bind.
- `subscription-release` compares the renewal shipping on the core subscription
  (charged with the amount every period) with the Woo shipping stored in the
  import map. A difference (`renewal_shipping_changed`) or a total that cannot
  be read (`renewal_shipping_unknown`) is not released; the line lists both
  totals and the difference each period. `--accept-shipping-diff` releases a
  difference after writing the accepted totals, time and channel to the map row
  (`shipping_diff_accepted`) and prints them on the line; a row whose
  confirmation cannot be written, or whose write changed no row, is not
  released (`shipping_accept_not_recorded`). A total that cannot be read cannot
  be confirmed with the flag. The same totals confirmed before are released
  without the flag. A failed read of the core subscription row refuses the
  release (`fulfillment_unknown`) instead of leaving it to the core.
- The plugin answers the core's release check
  (`ys_ec_subscription_import_release_blockers`), so the release button on the
  core subscription page is blocked the same way: `shipping_diff_unconfirmed`
  with both totals, the difference and the command to confirm it,
  `renewal_shipping_unknown`, or `import_map_unreadable`. Cores without the
  check keep the earlier behaviour.
- A subscription whose product ships nothing on the target site but carries
  shipping (a renewal shipping other than 0.00, or Woo shipping) is not
  released (`fulfillment_mismatch_shipping`), not even with
  `--accept-shipping-diff`: the core renews those only without shipping. The
  message gives both totals and the next step for each case; the import report
  flags the row (`:fulfillment_mismatch_shipping`) and counts it.
- A subscription claimed by two or more import map rows is not released
  (`import_map_duplicate`); every row is listed. Map rows of one target are
  read in id order.
- Rows imported as not needing delivery details are classified again on a
  rerun in skip mode and bound when the product ships now.
- Subscription map rows are read back after writing. A new row that was not
  written fails the import row (`blocked:map_write_failed`, with the core
  subscription id and what to do); a rerun update that was not written is
  reported as `existing:map_not_updated`.
- A rerun in skip mode records a missing Woo shipping on rows already bound
  (`existing:woo_shipping_recorded`), so their release can compare it. The
  message for a total that cannot be read gives a next step for each side: check
  the Woo shipping on the source site and rerun, or, since the YS CART admin
  cannot edit a renewal shipping, cancel and have the customer subscribe again.
- The closing error of `subscription-release` offers `--accept-shipping-diff`
  only for subscriptions whose renewal shipping differs; those whose total
  cannot be read are counted on their own, without the flag, which cannot
  release them.
- `import_map_unreadable`, and `lookup_failed` from `subscription-release`,
  give a next step for the cause: a missing map table is created when the
  plugin is activated (deactivate and activate it again; on a
  network-activated multisite, activate it on each site), and a failed read on
  a table that is there is released again or checked by the host. Neither asks
  to release later or stops without a next step. The table check matches the
  table name literally (escaped for `LIKE`), and a table check that fails or
  throws counts as a failed read: `subscription-release` prints that
  subscription as `lookup_failed`, goes on with the others and counts it in the
  closing line.
- A dry run that flags `:fulfillment_mismatch_shipping` says the Woo shipping
  can be set to 0 on the source site before exporting again. A row that would
  adopt a core subscription (`would_adopt`) keeps that subscription's renewal
  shipping, so this is offered only when it is 0.00; otherwise the line names
  the subscription and its renewal shipping and says to cancel it and have the
  customer subscribe again, and when it cannot be read it points to the release
  message.
- The next step on a `:fulfillment_mismatch_shipping` line follows what the
  release will do with that subscription, using the release's own checks. When
  the release does not refuse it for this (for example its fulfillment
  contract is `physical` after binding, or an older core has no renewal
  shipping column), the dry run, the import report (`adopted`) and a rerun
  (`existing`) no longer say the release refuses it or to cancel; they say
  that a renewal shipping that differs from the Woo shipping has to be
  confirmed, and one that cannot be read is handled as the release message says.
  On a rerun, a difference already confirmed with `--accept-shipping-diff` for
  the same totals is not asked again (the release takes the same record), and
  when the subscription cannot be read back the line says the read failed and
  to import again, instead of the wording for a new subscription.
- Pickup store sources: the built-in order now reads `_wpbr_tcat_selected_store_id`
  first, then `_shipping_payuni_storeid` (name and address from the PAYUNi keys,
  missing ones from `_wpbr_tcat_selected_store_data`). Store data only fills
  the name and address of the same store; an id found only in store data is
  used after every source's own id keys. Payment plugin card keys are never
  read as a store or a birthday. The export card's store
  sources field (job option `pickup_store_sources`, orders and subscriptions)
  adds sources read before the built-in ones.
- A subscription mapped to a home delivery method (core shipping type `home`)
  ignores a leftover pickup store and binds with the address; the report line
  ends with `:pickup_store_ignored`.
- Subscription reports name the pickup store source (`pickup_store_layout`) and,
  when a store was skipped, where the address came from
  (`recipient_address_from`). A core refusal message that repeats the sent
  recipient or store values is dropped; the code stays. The core's allowed
  method and provider codes (`import_bind_method_not_allowed`,
  `import_bind_allowed_methods_unreadable`, `import_bind_allowed_methods_unavailable`,
  `import_bind_method_no_fulfillment_provider`, `import_bind_destination_not_supported`)
  have their own field summary labels.
- A subscription completed by hand in the core after import is reported as
  `fulfillment_bound_in_core` on a skip-mode rerun (core code
  `import_bind_not_legacy`), not as an error, and is not sent again.
- Import reports start with a field summary (`field_summary`): imported,
  missing and skipped counts with reason codes per field. A finished import job
  always shows its report button in the job list. Store credit and points are
  not imported in this version.
- Meian referral data from the old Meian plugin moves with the store. Product
  exports carry `is_shopcom`. Order exports carry `shopcom_args` (only
  `transfer`, `cancelled` and `errorMessage`; an error text holding the word
  `token` in any case or form is replaced as a whole), `_RID`, `_Click_ID`, `shopcom_order_total`,
  `shopcom_commission_amount`, and the order number and order date (old site
  time zone) the old plugin reported. Renewal orders do not carry
  `shopcom_order_total`, because that is the amount of the first order. The
  product and order manifests carry the five old plugin settings and the old
  plugin folder name. No option whose name holds `token` is read or exported.
- After a product or order import, and before the package is deleted, the
  Meian data is handed to the YS CART Meian plugin through `ys_meian_import_v1`.
  Source ids become new site ids, 200 records per call, and the settings go
  with the first call. When the Meian plugin is not active, the report says how
  many records the package holds and that importing again after enabling the
  plugin adds them; the import is not blocked. A rerun sends the old site's
  current data. The Meian plugin moves an imported row forward when the new
  site has not acted on it yet (so a cancel or create the old site already sent
  is not sent again), and keeps rows the new site has acted on. The order line
  of the report counts new, updated, already there and left alone (already
  handled on the new site) separately and leaves out zero counts other than
  new. Report lines
  give counts and reasons only, never a RID or a Click_ID. An error writes one
  report line and never fails the import job.
- An order import hands the Meian data over twice, both times from the same
  package. Before any order is changed, the orders the new site already has
  are handed over, so an hourly Meian run in the middle of a second import does
  not send a cancellation the old site already reported. After the import the
  whole package is handed over again for the orders built this time. Orders
  the first hand-over moved forward are counted as such in the report, not as
  already there. Orders the new site cannot find are only counted the first
  time and listed by old order number the second time.
- Each request spends at most 20 seconds handing Meian data over. At the limit
  the progress is saved in the job options and the next batch goes on. No
  order is changed before the first hand-over is done, and the job is not
  completed before the second one is done.
- The Meian data is handed over only when the new site's Meian plugin has the
  three things this needs: `YSMeianImporter::ORDER_DONE` with `updated`,
  `YSMeianDispatcher::importAwaitingSwitch()` and
  `YSMeianOrderPanel::ADJUST_UNKNOWN_NOTE_HELD` (the plugin's version number
  does not tell). With an active but older plugin an order import does not
  start: the import screen refuses to create it (the package stays; order
  import jobs are only created from the import screen), and a job whose Meian
  plugin was replaced by an older one after it was created stops before its
  first batch without changing any order or handing anything over, and is not
  queued again. The screen and the report say to update the Meian plugin within
  24 hours, then run the next batch; the report keeps one line for the reason
  however often the batch is run, and each stop touches the job so the package
  is not cleared (packages of jobs not updated for 24 hours are). `wp
  ys-wc-import job-run` prints the same sentence and ends with an error (exit
  code 1). After the update, running the next batch of the same job goes on and
  does the first hand-over. An ordinary error in the first hand-over keeps the
  orders it had already added or updated in the counts. A product import
  goes on and the report says to update the plugin and import again. Sites
  without the Meian plugin import as before.
- The report says when the Meian plugin could not save the settings (instead
  of listing them as carried) and when the product XML for the old address
  could not be written.
- When the core reports that the outcome on the database connection is
  unproven, the Meian hand-over passes that on (the job stops and keeps its
  lock, as for other imports) instead of writing a report line through the
  same connection.
- A hand-edited package line hands over only the five meta with text values,
  and `shopcom_args` with its three keys only.
- Imported order items never carry a subscription id: the Meian plugin reads
  that column to spot renewals, so an old renewal would be reported again.
- Invoices: when an overwrite rerun finds the package's new number already
  recorded (an earlier rerun was cut between its two writes) while the old
  imported number is still issued, the old number is voided now
  (`number_changed`); in skip mode it is left and listed
  (`number_changed_kept`).
- Refunds imported from the old site say so: the reason of each record-only
  refund entry starts with 「舊站退款：」, or is 「舊站退款」 when the old site
  gave no reason (still 500 characters at most).

#### Changed

- Import report rows read in Chinese for the store: a failed order or customer
  row says which one (old order number, or the old order's own id when there
  is no plain number; old member id), why, and the next step, for every reason
  the order and customer imports can fail with. The price rows
  (`variant_not_for_sale`, `product_price_missing`, `variant_price_required`,
  `price_negative`), the three `existing` values and the price field names
  read in Chinese too; the screen and the CSV share the same sentence.
- The summary rows are called 匯入摘要 in the CSV as on the screen.
- The two "no role" lines of the customer export list at most 200 member ids,
  so the closing "另有 N 位沒列" always fits in the line. A report line cut at
  2000 characters stops before a number it would split, instead of leaving
  half an id that reads as another member.
- Report details also leave out shipping name, display name, login, city,
  state, district, birthday and carrier number (`name` stays: product names
  use it).
- "Skip imported" meeting a simple product without a price that is already on
  the new site leaves it alone and reports `product_price_missing_kept` with
  its own list line (check whether it is on sale at 0), instead of "published
  ones go in as drafts". A variation not for sale that "skip imported" left
  alone is listed apart too, instead of "not created".
- A rerun takes the next cycle date as the store's answer for a past old-site
  date only when the new-site row differs from the date the plugin recorded.
  A row that holds the next cycle date because the first import rolled it
  forward follows the old-site date like a first import of the same export,
  so the old-site period is charged after release instead of being skipped
  and reported as `merchant_next_cycle`.
- Custom field values of order and subscription items keep their lines: the
  start and end of paragraphs, list items, `div`, headings, quotes, `pre` and
  table rows become new lines, table cells stay one space apart, other tags go
  and their text stays, existing new lines stay, spaces inside a line collapse
  and empty lines go. A `<br>` (with attributes or written as an entity too)
  becomes one space as in names, so a value that repeats an item name (a
  bundled item's title) equals that name letter for letter. Item names still
  become one line.
- A `<br>` with attributes (`<br class="x">`, `<br clear=all>`) counts as a
  line break in names too.
- Tags written as entities (`&lt;b&gt;`) are removed after the one entity
  decoding, like written tags; entities are still decoded only once.
- `subscription-release` prints, before it asks (and with `--yes`), how many
  of the given subscriptions are due on the next hourly run after release
  (next payment date passed by at most one period), each with its date, the
  amount each period (next amount plus renewal shipping) and whether the card
  is charged or a manual renewal order is created, and the total per
  currency. The list only reads.
- The SQL backup card and the wizard backup step download the backup directly.
  The page fetches the backup itself and saves it only when the response is
  HTTP 200 and the file starts with the backup header and ends with the
  completion marker and a `v2` signature line. Only then are the restore form
  and the wizard's next step enabled. A refused download (prefix overlap, unsafe
  charset, permission), an incomplete file or a network error keeps them locked
  and shows the reason. Each new download locks them again until it succeeds.
  The browser holds the whole backup until it is saved. For large databases a
  second link, 「直接下載（大型資料庫）」, keeps the plain streamed download on the
  same route (same permission, nonce and charset checks): the browser saves the
  file directly, and this download does not unlock the restore form or the
  wizard step. The admin page notes that the gate only guards against operator
  mistakes, and that sites using a PWA or a caching plugin should exclude
  `wp-json` from the cache.
  The server-side backup list and delete actions are removed.
- Bundle the reviewed YS Plugin Hub Client 2.0.7 runtime, use its REST controller,
  and remove the obsolete Hub Ajax controller.
- Require PHP 8.2 in the plugin metadata and root Composer package constraint.
  The vendored Hub Client Composer metadata and importer package behavior remain
  unchanged.
- The wizard's final summary marks each item whose job counted errors with
  「需處理」 next to its counts.
- Subscription rerun: when the old site's renewal shipping changed, the map's
  Woo shipping is updated together with the fixed renewal shipping, so release
  compares the same amount. The line reads
  `existing:woo_shipping_changed(from <old>, to <new>)` with the lock result,
  and a dry run reports `existing:would_change_woo_shipping(...)`. When the core
  did not write the new amount, release is refused with the facts the right way
  round (the new site would charge less).
- Customer export: accounts are chosen by capability, not by role name. Every
  account is exported except those that can manage the site
  (`manage_options`) or the shop (`manage_woocommerce`); members whose only
  role is a custom one are no longer left out. The export option `roles`
  (customers only; role codes, comma or line separated) limits the export to
  accounts with one of those roles. The export report has one line per role
  with the accounts exported and skipped and why (an account with several roles
  counts under each), and the job's success count is the number exported.
  The package carries each account's role codes (`roles`).
- Customer import: an old-site role is added only to an account this import
  created from the same source, and only when the new site already has that
  role and it grants nothing beyond a customer (`customer` and `subscriber`
  capabilities, `read`, `level_0`). A role the new site lacks is never created;
  the member is created as a customer and the report lists the role with the
  old-site member number (`role_not_on_new_site`, `role_more_capabilities`).

#### Fixed

- Customers: importing again with "overwrite imported" now brings the password
  the old site has now when the new site still has the one the import wrote
  (`password_updated`, through the same conditional write). Until now a password
  was brought only once, so a customer who changed it on the old site between
  the test import and the final sync had to log in with the old one. A password
  changed on the new site, or replaced by WordPress after a login there, is kept
  (`password_kept`), also when it changes while the import writes; an account
  that can open the dashboard (`manage_options`, `manage_ys_ecommerce` or
  `edit_posts`) keeps its password (`password_kept_admin`). "Skip imported"
  still only fills passwords not brought yet. No hash or an unsupported one in
  the package leaves the password and the mark alone. The account mark keeps the
  sha256 of the hash written (`written`) and, before each write, of the one about
  to be written (`next`), so a run stopped between the write and the mark is
  recognised; marks written before this change carry no digest and are left as
  they are (`already_imported`). The hash itself still goes only to `user_pass`.
- Subscriptions: when a rerun was blocked and asked the store to set the next
  cycle date, and that date was also the one the plugin had recorded (for
  example the first import had rolled the row forward to it), setting it did
  not count as the store's answer: the next rerun moved the row back to the
  old-site date and release would have charged that period. The block now
  records the date it asked for (`source_sync.asked_next_payment`), and a rerun
  that finds the row on that date keeps it as the store's answer
  (`merchant_next_cycle`). A block for another reason in between (for example
  the quantity or a pending cancellation) keeps the date asked for. The same
  holds when the core refused the move, except when the row already sits on the
  next cycle date: then nothing is asked (setting the same date would be no
  answer), and the step says a rerun tries the move again.
- Subscriptions: the report note after following an old-site date said "the
  period the old site charged is not charged again" also when the old site had
  moved its date earlier without charging. It now says the old site did not
  charge that period and the new site charges it after release; for a next
  cycle date the store set it says the old-site period is not charged on the
  new site.
- Subscriptions: after the store confirmed delivery details that cannot be
  bound, a block for another field (for example the quantity) no longer adds
  the step about the shipping method map.
- `subscription-release`: an amount without a currency no longer leaves a space
  before the comma.
- The subscription's own invoice: the import sends only the fields the invoice
  type uses (no tax id, company name or donation code on a personal invoice; no
  carrier or donation code on a company invoice), so fields it does not use are
  neither sent nor reported. When the core's check (core 3.0.6,
  `YSSubscriptionImportInvoice::parse()`) still empties a field, the import now
  says so: the row of a subscription whose invoice is sent (or would be, in a
  dry run) carries `invoice_cleared` with the field names and reason codes, and
  the summary counts them per field. No value is written to the report.
- Long id lists at the end of the import report were cut at 2000 characters on
  the screen and in the CSV, so the last ids and the next step went missing with
  no hint (for example 300 orders whose Taiwan address was left as it was). A
  list that does not fit is now split over several rows, each a whole sentence
  with the total count and the next step, ending in "(row k of n)"; every id
  shows on the screen and in the CSV. The same applies to the member ids of
  accounts without a role in the customer export and to the Meian orders the
  new site does not have.
- Report wording: a placeholder product that cannot be made no longer tells the
  store to import the products first; a member created by this import whose
  details the core refused is reported with its own reason
  (`Unable to fill new YS CART customer.`) instead of "left as it was", and its
  next step is a rerun with "overwrite imported" (a rerun that ignores imported
  rows takes the member as existing and fills nothing); a
  product below 0 no longer mentions the variant's product going to draft, and
  the list at the end of the report has one list for products and one for
  variants (`price_negative`, `price_negative_variant`).
- `token-export` counted ended subscriptions (pending cancel, cancelled,
  expired) in `Subscriptions:` and read their cards, although the subscription
  export only carries their number and status. They are skipped, so the count is
  the subscriptions whose card was read.
- A subscription whose exported delivery details cannot be bound at all (for
  example no street address, an unmapped shipping method or an unusable store)
  was blocked again on every rerun, even after the store rebuilt it with "delivery
  details already fixed in the admin". The rebuild now records a digest of the
  reason and the export's delivery fields (recipient, store, shipping method,
  order shipping address, billing country); reruns of the same export are not
  blocked, and a change to the reason or any of those fields blocks again.
- Bundle products (WooCommerce Product Bundles, type `bundle`) were left out of
  the product export without a report line, so old order lines for them had no
  product. They are exported as normal products (type `bundle`, also when the
  bundle plugin is off) and always imported as simple products in draft, with
  one `bundle_imported_as_draft` report line each; the bundle contents are not
  carried. Products of other types the export leaves out are listed once in the
  export report (`product_skipped:unsupported_type`, with the type and name).
- The order export lists, once per product, order lines whose product is gone
  from the old site or is not in the product export
  (`order_item_product_not_exported`, with the reason, the line name and the
  first old order number; up to 500 per export).
- The coupon export says what each assigned and excluded product is on the old
  site (`product_refs`, `excluded_product_refs`: product, variation with its
  parent, not exported with the reason, or gone), and lists it per coupon in
  the export report (`coupon_product_refs`, coupon id only).
- Coupon export: WooCommerce's temporary usage holds (`_maybe_used_by_*`,
  `_coupon_held_*`, whose values are member ids or emails) are no longer copied
  into `meta`; `conditions` lists another plugin's setting only when it is set
  (not empty, `no`, `0`, `false`, `null` or an empty list), so a coupon whose
  plugin fields are all unset no longer looks restricted. The coupon plugin's
  role limit is carried as `customer_roles` (lower-case role slugs, from a
  stored list or a comma list) with `members_only` when there is one. The
  README maps every exported field to the YS CART core 3.0.7 coupon import.
- A variation left over after its parent was changed to a simple or bundle
  product is no longer counted as an exported variant: it is `not_exported`
  with `parent_type:<type>` (the product export writes variant rows only for
  variable parents), in coupon product refs and in the order item checks.
- A coupon role list longer than 2000 characters is still read in full into
  `customer_roles`; only the copy in `meta` says `too_long`.
- Member "update" and order "overwrite" write the billing and shipping address
  from the old site again (Taiwan county and township in the new columns), as
  the second-import rule says. Keeping an address changed on the new site is
  now the import option `keep_new_site_address` ("保留新站改過的地址",
  customers and orders, off by default). With it on, a group whose columns were
  only moved no longer records a digest, so the same package imported again
  still keeps it; and a group holding nothing but a country (the core's default
  `TW`) counts as empty and is written. A kept address group keeps its name and
  phone too (no old-site recipient on a new-site address); a kept member
  billing group also keeps the member phone and country. The order billing
  email is still written. The note under the option says so.
- Four more Taiwan address shapes are converted: the county and township
  columns swapped, "county + township" written in the township column or in
  the county column, and a street address that starts with "county +
  township" while the columns are empty or agree with it. Each converts only
  when both names are on the core list, the columns and the street give one
  answer, and a filled postcode belongs to that township (the core list's
  postcodes are now read as well); the street address is cut only in the
  last shape. Anything else is left as it is and listed as before. The report
  counts each shape on its own (`state_city_swapped`, `county_town_in_city`,
  `county_town_in_state`, `split_from_address`).
- Accounts without any role are exported only when they have an order or a
  subscription on the old site (then imported as customers with their
  password); the others are not exported. The export report gives the two
  counts on separate lines, each followed by the old member ids (no names; up
  to 500 per line, the rest counted).
- Role codes with capitals or a space inside (for example `VIP Member`) are
  read by the customer export, the `roles` export option and the import, all
  with the same pattern. An account whose roles are all unreadable is no
  longer taken for one without a role: it is exported like other roles and
  counted on its own report line (the code is not printed).
- The coupon role limit uses the same role code pattern (capitals kept, a
  space inside allowed), so the coupon names the code the member gets on the
  new site. Codes that cannot be read go to `customer_roles_unreadable` and a
  `coupon_roles_unreadable` report line; the coupon keeps its role condition
  (the import disables it) and stays members only.
- Variant prices use the variation's own price only (YS CART core rule
  `YSVariantPriceRule` when the core has it); the product's price is not used.
  A variation with no price of its own is not for sale on WooCommerce: it is
  not created, its product keeps the old site's status, and the report lists it
  (`variant_not_for_sale`, not an error, with `existing`: `none`, `disabled`
  when an earlier import wrote it and "update" now disables that row, or
  `kept` under "skip imported"). A non-number or a price below 0 is not
  written (never stored as 0), its product is imported as a draft, and the
  report lists it (`variant_price_required`). A product or variation price
  below 0 is not written either (`price_negative`).
- A simple product with no regular price and no price is never published at 0:
  a published one is imported as a draft and listed (`product_price_missing`).
- Variations disabled on the old site (WooCommerce `private`) are exported with
  their `status` and imported disabled (core `is_active`); the report gives one
  line with the count. Older packages without the status import as before
  (enabled).
- Connection lost inside an import transaction, remaining gaps: an invoice row
  that took effect on the new connection on an order id the server took back is
  deleted with that order (only rows the import wrote; `new_order` is `check`
  when the delete fails), and the connection is checked before the invoice
  write. A map row and order source row that point at a new order confirmed
  missing (the map write landed on the new connection) are deleted, so a rerun
  creates the order instead of failing on an order it cannot read; the order
  is reported as `none` (`check` when they cannot be deleted or the order
  cannot be read). Products on older cores and variants check the connection
  before each write step, and a variant map that points at a missing variant
  row is treated as new (the variant is created again and the map moved)
  instead of counting an update of 0 rows as imported.
- E-invoices: a number renumbered at the source and then voided there again
  also voids the old imported number in "overwrite" (skip mode lists it as
  `invoice_number_changed` with `kept`). A manual-issue mark the store
  cancelled on the new site (the import note is still there) is not added back
  by a rerun; when the import itself takes its mark off, its note goes too. An
  order that has invoice data from both plugins takes the one with an invoice
  number (Giveme first when both or neither have one). A company tax id that is
  not 8 digits is still imported as a company invoice and listed per order
  (`invoice_tax_id_invalid`, order id only).
- Guest members made from orders (no member for the billing email on the new
  site) got an empty name and empty address lines: the order import mapped the
  billing address and the member import mapped it again. The billing address is
  now passed as the order has it and mapped once. Re-importing the orders with
  "overwrite" fills in a guest member this source's order import made, for each
  address group still exactly as the earlier version wrote it from that order
  (Taiwan addresses in the new layout); groups changed on the new site are not
  written. The report lists the orders whose buyer was filled in
  (`guest_customer_filled`), still has an empty name or address that does not
  match the order (`guest_customer_kept`) or could not be written
  (`guest_customer_not_written`), by order number only.
- Taiwan addresses were imported in the Woo layout (county in `state`,
  township in `city`, no `district`), while YS CART keeps the county in `city`
  and the township in `district`. Customers, orders and subscriptions now share
  one conversion (`YSCwciTaiwanAddress`) that uses the YS CART core's own
  county and township list (`assets/js/ys-ec-tw-zip-data.js`) and only when the
  country is Taiwan: a county in `state` with one of its townships in `city`
  moves to `city` and `district`; the same county in both keeps only `city`;
  both empty with a street address that starts with a county and one of its
  townships is split (the longest township that fits). 臺 is compared as 台,
  English after the county name is ignored, and the values are written as the
  core list writes them. Anything else is left as it is, counted and listed by
  order, member or subscription number (never the address). When the list
  cannot be read, or its layout is not the expected one (22 counties, one
  county per line), nothing is converted and the report says so.
- Re-importing with "update" (customers) or "overwrite imported" (orders)
  rewrites an address an earlier version imported in the Woo layout. An
  address changed on the new site is not overwritten: only a county or
  township left in the wrong column is moved, and the report lists those
  members and orders. Customers keep a digest of the addresses this import
  wrote (in the import map), so a later re-import still follows old-site
  changes. "Skip imported" does not touch existing addresses.
- Subscriptions: home delivery needs a county, so a recipient address with no
  county after the conversion is not sent to the core
  (`recipient_city_missing`); the subscription stays held in the import gate,
  and the report lists the subscription numbers with the next step. A
  subscription an earlier version bound with the Woo layout is not reported as
  changed on a rerun; it is listed so the county and township can be corrected
  on the new site's subscription page (the core does not let an import change
  bound delivery details).

- An e-invoice the old site voided and issued again under a new number (for
  example to add a company tax ID) kept the old number on the new site, and a
  later refund there would void the wrong number. "Overwrite imported" now marks
  the old imported number as voided, with a note, and records the new number;
  only the new site's record changes, nothing is sent to the invoice platform.
  "Skip imported" leaves it and lists the order. An invoice with a valid number
  but an unknown issue type or buyer details that do not fit is now recorded
  (buyer details left empty), so the new site will not issue a second one. Every
  order whose invoice number was not recorded as on the old site is now listed
  in the report (`invoice_number_changed`, `invoice_recorded_without_buyer`,
  `invoice_not_recorded` with the reason), not only counted in the summary.
- A cancelled or refunded order could be left as "processing" when the database
  connection dropped and came back during the import. WordPress reconnects on
  its own and sends the statement again; the database had already undone the
  unfinished work, and everything after the reconnect took effect at once, so a
  later failure could no longer be rolled back, and a rerun did not repair it or
  created a second copy of a new order. Each import transaction now marks its
  connection before it starts and checks the mark before writing and before and
  after committing; the status switches only apply on the marked connection. A
  row whose connection changed is not counted, nothing more is written, and it
  is reported as `transaction_connection_changed` with the new-site order id. A
  new order the reconnect left behind with nothing pointing to it is deleted
  through YS CART so a rerun creates only one (`new_order: deleted`);
  `new_order: check` asks for a manual check of that order. The mark is also
  checked before each order item is written: an open order re-imported with
  "overwrite" that lost the connection while its items were added again got the
  rest of them a second time (two items became four). An existing order
  reported this way is put right by re-running it with "overwrite".
- Chinese names were the wrong way round. WooCommerce keeps a given name and a
  family name, and import put them together as 「小明 王」 on orders (billing,
  recipient, orderer), members, subscription recipients and invoice buyers, so
  delivery labels printed them reversed too. Names now read 「王小明」: no
  space when both parts are Chinese, with a full name typed in one box, the two
  boxes swapped, two-character family names and 「先生」「小姐」 handled;
  Japanese and Korean names also put the family name first; a Chinese family
  name with an English given name reads 「王 Amy」; English names stay
  「Amy Lin」. When the rule cannot tell, both parts are kept. A site already
  moved with an earlier version runs `wp ys-wc-import name-order` to list the
  names to change (orders not shipped yet first) and adds `--yes` to write
  them; only names still exactly as imported are changed, and recipients of
  orders that already have a shipping label are left alone. Subscriptions whose
  delivery details were bound with the old order are listed for the
  subscription page and are not held on a re-run.
- A subscription re-run followed only whether the old site ended it and its
  next payment date. A customer who changed the quantity, switched card or
  turned automatic renewal off on the old site after a test import was
  released with the old values. Re-runs now compare each subscription that is
  still in the import gate with the new export, worked out by the rules of the
  first import: the product, variation, billing period, quantity, amount (to
  the cent), saved card, payment method, renewal mode (automatic or manual),
  end date and the bound delivery details (asked again with the same import
  ref; the core only answers same or different). Any difference holds the
  subscription (`existing:source_changed`, the fields in `changed_fields`)
  and both release paths refuse it; nothing is copied over by itself. An
  export the first import would refuse now (for example a discount) is
  `existing:source_not_importable`. A column the core row does not have is not
  compared.
- Rebuild from a package. Name the YS CART subscription ids in
  「照這份套件重建」 on the subscription import form, or run
  `wp ys-wc-import subscription-rebuild <job id> <subscription id>...`, which
  creates a new import job from the package and maps of that job. The
  quantity, amount, saved card, payment method, renewal mode and end date are
  changed to the export through the core subscription update and read back;
  the subscription stays in the import gate (`existing:rebuilt`). Only
  subscriptions still in the gate and never released are rebuilt; a different
  product, variation or period, or an export that cannot be imported now, is
  refused (`existing:rebuild_refused`). Delivery details are changed on the
  subscription page first and confirmed with 「收件資料已在後台改好」
  (`--fulfillment-done`); the confirmed details are recorded so the same
  export does not hold the subscription again.
- A check-only (dry run) re-run said `existing` for every imported
  subscription. It now goes through the same checks and says what the real
  run would do: `would_trash`, `would_block:<code>`, `would_sync_next_payment`
  (with the date), `would_rebuild`, `would_record_discarded`. Nothing is
  written. The bound delivery details are not compared in a dry run.
- When the old-site next payment date had passed by less than a period and the
  date on the new site had been changed, the report told the store to set the
  past date, which the subscription page refuses. It now names the next cycle
  date and takes it once the store sets it (`merchant_next_cycle`).
- Names showed HTML on the new site. WooCommerce product names often carry
  `<br>` (for example 「自選６入禮盒<br>含運組」), and the store front,
  cart, orders and reports printed it as text. Import now cleans product names,
  product attribute names and options, variation attribute names and values,
  order and subscription item names and item custom field text (JSON values
  are left alone) through one function, `YSCwciPlainName`: `<br>`, `<br/>`,
  `<br />` and `</br>` (any case and spacing) become one space, other known
  tags are removed, HTML entities are decoded once, runs of spaces, tabs, line
  breaks and no-break spaces become one space (full-width spaces are kept) and
  the ends are trimmed. `hr`, `img` and `wbr` are always removed; for
  other elements the closing tag is removed and the opening tag only when it
  has an attribute or the same text has its closing tag, so 「<S號>」, `3<5`
  and a lone `<S>` are kept. A name that would end up empty keeps its original
  text and gets one `name_markup_only` report line listing the field
  positions only. Packages exported before this fix are cleaned on import.
  Export runs the same rule without decoding entities, so a new package and an
  old one import to the same names. Product descriptions and short
  descriptions keep their HTML. The coupon export cleans the description the
  same way.
- Tracking numbers, e-invoices, the recipient phone, member registration
  dates and account names were not carried. Order export now carries the
  tracking number (`_tracking_number`, else the first WooCommerce Shipment
  Tracking entry), the Giveme e-invoice (`_wpbr_giveme_ei_*` and the issued /
  voided time from the order notes) and the recipient phone
  (`get_shipping_phone()`, else `_shipping_phone`); customer export carries the
  account first and last name and the shipping phone. Order import writes the
  tracking number and the invoice buyer columns on the order and one Giveme
  invoice row (issued or voided, dated the issued time, `raw_response` only
  `{"source":"woocommerce"}`) without calling the invoice platform, so the new
  site does not issue a second invoice; an order that already has its own
  active invoice is left alone. A refused invoice row rolls a new order back
  (`invoice_record_failed`). Overwrite follows a void made on the source later
  for rows it imported; skip mode only fills empty values. Accounts the import
  of the same source created get the source registration date (UTC in
  `user_registered`, site time on the member row) and first and last name
  (update follows the source, skip fills empty); guest accounts made from an
  order take the order date, only moving earlier.
- Cancelled, failed, timed-out, refunded and trashed orders were imported
  without any items: the YS CART 3.0 core refuses `YSOrder::add_item()` (returns
  false) while an order is in one of those statuses, and the result was not
  checked. The order is still created with its final status; inside the same
  transaction the status is switched to processing for the items and back,
  both times with a conditional update that keeps `updated_at` (no event, mail
  or stock change, nothing visible outside the transaction). Every column ends
  up as on a core that takes the items directly. An item that is not written
  rolls the whole order back and is reported as `order_item_failed` with the
  order number, the item position and the source item id. Skip and overwrite
  re-imports fill the items of an imported order that has none
  (`order_items_backfilled`), once.
- Writes whose result was not checked now stop or report: the order's source
  created time, removing old items before an overwrite, the order source row
  of a new order (`order_source_write_failed`; reported for orders already
  imported), the customer row update (`Unable to update YS CART customer.`),
  variant, digital file and attribute rows of products, download permissions,
  and the skip-mode shipping fill (`shipping_backfill_failed`). A refused
  variant or digital file insert no longer maps the id of an earlier insert.
- Table checks escape the table name for `LIKE` before `SHOW TABLES LIKE`
  (`_` and `%` are wildcards there). Before, another table whose name matched
  only through a wildcard and sorted first came back instead, and a table that
  was there counted as missing: an order's download permissions were not
  exported, importing an order did not write its source row and looking an
  order up by its source id found nothing, and deleting a YS CART order left
  its source row (with the billing email) behind.
- Refunds made on the source site were not imported, so a partly refunded order
  showed its full total as refundable. Order export now carries each refund (id,
  amount, reason, time, whether the gateway made it). Order import writes the
  refunded amount and one record-only entry per refund, up to the order total,
  without calling a gateway, sending mail, changing stock or the order status.
  Overwrite replaces only the part that came from the source site, reading the
  order under a row lock, and keeps refunds made on the new site; skip mode
  fills only orders with no refund data. Orders that already have refunds
  without an import mark are left alone and reported as `refund_kept`, and so
  is an order with a refund on the new site that is not finished yet.
- Orders imported as `pending` or `offline_payment` were timed out by the
  core's overdue schedule, which looks only at the creation time, and that
  transition could add back stock the order never took. The import no longer
  writes these two statuses. A source `pending` order without payment evidence
  is written as `timeout`, which can still be paid again; source `on-hold`
  orders, orders with payment evidence and unknown source statuses become
  `abnormal` with a note and a `review:` report line. The status list on the
  import screen shows these results and no longer offers the two statuses.
- Overwriting an imported order failed for every order because the update sent
  `status`, which the core refuses. The update now leaves `status` out. The
  status is rewritten only while the order still has the status the previous
  import gave it (compared in the same SQL statement); a status changed on the
  site is kept and reported as `status_kept`. The rewrite does not go through
  the status transition, so it sends no mail and runs no status side effects.
  `payment_detail` keeps keys added on the site and adds new import notes
  without repeating existing ones. When the status is kept, the import marker
  keeps the status the import wrote (an older import without a marker gets
  none), so later overwrites keep the site's status too.
- SQL backups no longer contain WordPress's per-request `%` placeholder. String
  values were escaped with `$wpdb->_real_escape()`, which replaces every `%` with
  a random `{64 hex}` string that only the same request turns back into `%`.
  Restoring in another request left that string in the data, so values such as
  `permalink_structure` (`/%postname%/`), text containing `10%` and serialized
  data (whose string lengths then no longer matched) were corrupted, while the
  signature still matched. Dumps now escape the same bytes as
  `mysqli_real_escape_string()` without any placeholder, so the dump depends only
  on the data, and restore sends each value to the database unchanged. Backups
  made since the SQL backup feature was added had this problem; backups made
  before 0.8.0 have no signature and are rejected anyway.
- Shape checks no longer accept a valid value followed by a newline. In PCRE,
  `$` also matches before a final newline, so a valid value plus one trailing
  `\n` passed; these patterns now end with `\z`. This covers the backup signing
  key, table and column names in backups, the other-site `options` table and
  multisite subsite checks, restore staging table names, the restore
  allowlist's table and column names, package refs, package file names, 0.7.x
  package paths, country codes and source site fingerprints.
- A `ys_cwci_backup_hmac_key` option with a trailing newline now counts as
  missing, like any other value that is not exactly 64 lowercase hex
  characters: restore is refused with the missing-key message, and the next
  download or activation replaces it with a new key.
- In backups, a table whose name ends with a newline is left out of dumps, does
  not mark its prefix as another site, and is not dropped as a leftover restore
  table. A column name that ends with a newline stops the download like other
  unsafe names. Table and column names with a newline inside a backup file were
  already rejected by the restore allowlist.
- A package ref, package file name or 0.7.x zip path that ends with a newline is
  not accepted, and the expired-package cleanup does not delete such a file.
  Country codes and source site fingerprints were already trimmed before the
  check, so their results do not change.

- Customer import report lines no longer copy the whole customer record or the
  raw error message (which could hold the email, name, phone or address). They
  keep the source id and one of this plugin's fixed reasons; any other message
  becomes `Unable to import customer.`
- Order, product, variation, downloadable file and download permission report
  lines no longer copy the whole source record or the raw error message. They keep
  the source id, a reason code (for example `order_create_failed` or
  `order_number_collision`), the order number for orders (`order_number`) and the
  names of the fields involved (`fields`). Errors this plugin does not recognise
  become `order_import_failed`, `product_import_failed`, `variant_import_failed`
  or `download_permission_failed`.
- An order, product or variation whose database COMMIT fails is no longer counted as imported.
  The result of COMMIT was not checked, so such a row counted as a success and,
  for variations and for products written in the import's own transaction (YS CART
  versions that do not commit imported products themselves), the temperature layer
  assignment still ran. The row is now rolled back,
  reported as `transaction_commit_failed` and counted as failed; nothing that
  follows the write runs for it. When the import runs again, the row is matched
  against the import map like any other: a row that was not written is imported
  again, and a row that was written is not created twice.
- An order, product or variation whose database transaction cannot be started is no
  longer written outside a transaction. The result of START TRANSACTION was not
  checked, so the row's writes went ahead one statement at a time, and a failure
  part-way could not be rolled back. The row is now not written at all, reported as
  `transaction_start_failed` and counted as failed, and no temperature layer is
  assigned for it. Running the import again imports it as usual. On YS CART
  versions that commit imported products themselves, this covers orders and
  variations; products there are committed by YS CART.
- A job that fails mid-batch no longer writes the raw exception message to its
  report row or returns it from the run. The row reads `job_batch_failed`, the
  exception class, one sentence on what happened and what to do next, and then
  keeps only the error codes, table and column names taken from the message, and
  the file:line where it was thrown; the original error text is not stored. The
  plugin's own upgrade notices (an older YS CART core) are kept word for word in
  place of the general next step. Backup restore errors use the same allowlist.
  A name is kept only if it starts with a letter or underscore and has no run of
  seven or more digits; a table name must also start with the site's table
  prefix.
- `token-export` stops with `row_unencodable` when a card cannot be written into
  the package (data that is not valid UTF-8) instead of sealing an empty row that
  only failed at import.
- A variation that is downloadable but not virtual (a physical item that also
  has files) was imported as not needing shipping (`requires_shipping_override`
  0). Shipping now follows WooCommerce's own rule, where
  `WC_Product::needs_shipping()` looks only at whether the product is virtual:
  such a variation needs shipping and still has its downloads.
- Attributes of variable and subscription products that WooCommerce marks as
  not used for variations (descriptive attributes, for example material or
  origin) were imported as YS CART variant axes. The storefront asks the
  customer to pick every attribute row and no variation has a value for these,
  so the product could not be bought. YS CART product attributes hold variant
  axes only, so these attributes are no longer imported; the report lists them
  once per product as `descriptive_attributes_skipped` with the attribute names
  (not their values). Simple products, and attributes in packages without the
  variation flag, are imported as before. Products imported earlier get their
  attributes replaced when the products are imported again in update mode; skip
  mode leaves them unchanged. A product whose attributes are all descriptive
  has its old attribute rows cleared too (the import command leaves an empty
  attribute list alone, so the import asks the Core to replace the rows with
  none). A product without any attribute in the package is left alone as
  before. When the clear is refused, or the Core has no attribute replacement
  command (`replace_product_attributes()`, missing in older Cores), the product
  stays imported, but the row counts as an error in the job counts (not as a
  success), because the product still carries the old axes and cannot be
  bought. The report says `descriptive_axes_not_cleared:<reason>`
  (`core_unsupported` for the older Core) with the product's source id and
  YS CART product id; an unproven clear stops the run for a check, like an
  unproven product import.

#### Upgrade notes

- Export jobs created before 0.8.0 that are still running stop with an invalid
  package id error and need to be created again.

#### Known limitations

- YS CART core 3.0.6 passes product titles through `sanitize_text_field()`
  when it saves them. Text that looks like a tag but is kept by the name
  cleaning, such as 「<S號>」, is removed there, and `3<5` is stored as
  `3&lt;5`.
- Triggers, stored procedures and events are not part of the backup. Restore
  replaces whole tables, so triggers on the replaced tables are dropped with the
  old tables and must be recreated by hand if a site uses them.
- Before MariaDB 10.6, a multi-table `RENAME TABLE` is not atomic DDL; a server
  crash in the middle of the swap can leave only some tables swapped. MySQL and
  MariaDB 10.6 or later are not affected.
- Restore does not check whether a backup creates a
  `<prefix><name>_options` table with a `siteurl` row. After restoring such a
  backup, that prefix counts as another site in the same database: later
  downloads leave out the tables starting with it that `$wpdb` does not list, and
  are refused when it covers one of this site's core tables.
- The import gate does not know whether the source site already charged the
  period of the imported next payment date; reconcile before releasing.
- This plugin ships no card mapper. Until the payment plugin registers one on
  `ys_wc_import_token_mappers`, `token-import` blocks every row with
  `mapper_missing` and writes nothing.
- The wizard does not include subscriptions; use the manual page or the REST job
  endpoints.
- Orders imported as `abnormal` show 訂單異常 to the customer until the store
  handles them.
- The mail block covers only mail sent through `wp_mail()`. Mail plugins that
  send without it, and webhooks for the core's order-created event, still go out
  during an import.
- Imported history orders are not linked to a subscription period, so neither
  the core's automatic cancellation nor the unpaid-order timeout touches them.
- Renewals on the new site charge only the card bound at import. The source
  payment plugin charges the customer's default card and tries other saved
  cards after a decline; the new site does not.
- Temperature layers need the multi-temperature add-on with its layer
  assignment service. Without it the layers are only reported as pending
  (`no_service`). With an older Core or schema the add-on cannot write
  variation layers; those are reported as pending (`unavailable`).
- The admin page stops automatic runs on `temperature_retry_required`; press
  「執行下一批」 again. Scheduled runs do not resume a stopped job by themselves.
- Imported subscriptions do not get a fulfilment or temperature profile.
- Descriptive attributes of variable and subscription products (not used for
  variations) are not carried over, because YS CART has no place for them;
  each product that had them is listed as `descriptive_attributes_skipped`.
  With an older Core that has no attribute replacement command, old attribute
  rows of a product whose attributes
  are all descriptive are not cleared (`descriptive_axes_not_cleared:core_unsupported`,
  counted as an error); remove them in the product editor.
- A subscription that already has a map row is not bound to a plan again when
  the import runs again. If its YS CART product sold without variants when it
  was created (for example a site that imported simple subscription products
  as `simple` earlier) and the product is later imported again in update mode,
  the product gets a plan but the subscription keeps no variant. Orders
  overwritten after that bind their items to the plan, so the initial order
  item and the subscription can name different variants.
- In skip mode a variation the new site does not have yet is added, also to an
  existing product that skip mode left alone.
- When a Woo product changes between a simple and a variable subscription
  after an import, importing it again in update mode adds the new plan or
  variations; the old
  plan row or variations stay in YS CART, still active, but the product's
  attributes no longer offer them.

## [0.7.16] - 2026-09-10

### Fixed

- Use Core's fixed source-product import command so the product, attributes,
  product downloads and durable source identities commit together. Core 2.61.5
  supplies this command; older cores without a catalog transaction owner retain
  their existing import path.
- Read Core product identities before retained legacy mappings, while legacy
  upserts and variation-download writers keep their own map row identities.
- Stop the batch and automatic UI loop when the original commit result cannot
  be proved. Keep the current cursor and expiring job lock for reconciliation.

## [0.7.15] - Unreleased

### Fixed

- Preserve the last product batch's processed, success and error totals when
  continuing into variants. Only the variants cursor offset resets to zero;
  completed product rows no longer disappear from the job counters.

### Compatibility

- Includes the 0.7.14 refused-update correction. Core 2.61 product creation and
  update through this importer still require the separate transaction integration;
  this progress correction does not enable that producer.

## [0.7.14] - Unreleased

### Fixed

- Treat a refused YS CART product update as an import error. The existing
  transaction rolls back before attributes, mappings or digital downloads are
  changed; the failed row is no longer counted as successfully imported.

### Compatibility

- This corrects failure reporting and preserves the existing import transaction.
  Product import with Core 2.61's native catalog transaction owner still needs
  a separate compatibility update; keep that import producer paused during the
  Core 2.61 rollout. Successful updates on compatible cores retain their prior
  commit behavior.

## [0.7.13] - 2026-09-07

### Changed

- Copy migrated WooCommerce digital downloads through the YS CART protected
  storage year/month key API when the core plugin exposes it. New files are
  written under `YYYY/MM/` inside the digital area, the unique-filename check
  runs against that month directory, and the returned `YYYY/MM/<file>` key is
  what the imported download row stores.

### Compatibility

- Cores without the year/month key API keep the previous flat layout, so the
  month partitioning is conditional on the newer core storage API.
- Existing flat storage keys stay readable and no stored file is moved.
- When the storage layer cannot confirm the target location is protected it
  returns no writable path, and the copy is refused without writing a payload.

## [0.7.12] - 2026-08-27

### Changed

- Register importer routes through the current YS CART admin REST registrar at
  `/ys-ecommerce-headless/v1/admin/woocommerce-import`. The legacy
  `/ys-cart-wc-import/v1` route set is now a priority-20 fallback only when the
  Core registrar is unavailable or does not dispatch.
- Localize both the `wp.apiFetch` path and absolute REST URL from the selected
  route base, removing private-namespace literals from the admin script.

### Compatibility

- Route callbacks, permissions, job execution, packages, SQL backups, and import
  behavior are unchanged.

## [0.7.11] - 2026-07-28

### Fixed

- Stop the bundled YS Hub Client library from declaring WooCommerce HPOS
  compatibility with its vendor file path. The importer retains its own valid
  declaration from the registered main plugin file.

## [0.7.10] - 2026-06-22

### Changed
- **擴充國別代碼別名表**：補上常見亞洲與跨境國家全名（Japan／Singapore／Hong Kong／China／Korea／Thailand／Vietnam／Indonesia／Philippines／India／Canada／Macau 等），避免這些真實國別被「無法辨識 → 一律台灣」的 fallback 靜默改成 TW。無法辨識者仍 fallback 台灣（刻意保留，處理台灣店家歷史髒資料如 TW450／email 字串）。

### Fixed

- Require the YS CART 2.56.1 customer-stat contract before reading or writing an order batch, route overwritten orders through the core update contract, and flush affected customers before advancing the cursor.
- Retry failed customer-stat flushes three times, fail the batch without advancing on exhaustion, and save progress plus cursor through one checked database update.

## [0.7.9] - 2026-06-18

### Fixed

- Refresh `ys_ec_order_sources.source_created_at` and source metadata when an
  imported Woo order is found through an existing source row, allowing
  overwrite re-imports to repair source timestamps as well as the YS order row.

## [0.7.8] - 2026-06-18

### Fixed

- Export Woo orders with `status=any` by default so historical custom statuses
  stored in HPOS, such as shipped/preparing-shipment states, are included even
  when their original status-registration plugin is inactive.

## [0.7.7] - 2026-06-18

### Fixed

- Export Woo order dates from the UTC timestamp instead of Woo's formatted
  local date string, preventing imported YS CART order dates from shifting by
  the site timezone.
- Allow order overwrite imports to refresh `created_at` from the Woo source
  package so re-imports can repair previously shifted historical orders.

## [0.7.6] - 2026-06-18

### Fixed

- Clear imported Woo postcode values longer than the YS CART order postcode
  column. This handles historical orders where address text was stored in the
  Woo postcode field.

## [0.7.5] - 2026-06-18

### Fixed

- Normalize imported Woo order country values to two-character ISO-like codes
  before creating YS CART orders. This prevents historical corrupted values such
  as full English country names, `TW450`, currency-like `MYR`, blank values, or
  email strings from failing against YS CART country columns.

## [0.7.4] - 2026-06-18

### Added

- Export Woo downloadable product metadata into product and variation records.
- Import mapped Woo downloadable files into YS CART `digital_files`, keyed by
  Woo source product or variation ID plus `source_download_id`.
- Backfill historical Woo downloadable order permissions into YS CART
  `download_permissions` after order import, preserving remaining/downloaded
  counts and expiry where Woo provided them.

## [0.7.3] - 2026-06-14 — 變體規格軸名 key 還原（修匯入造成的前台亂碼）

### Fixed

- **變體 attributes 的軸名 key 寫入 percent-encoded 亂碼**：WooCommerce 對 custom（非 taxonomy）
  attribute，`WC_Product_Variation::get_attributes()` 回傳的 key 是 `sanitize_title(規格名)`
  （中文 → `%e5%95%86...`）。原 `ProductExporter::serializeVariation()` 直接帶過，導致
  YS CART `product_variants.attributes` 存入編碼 key，前台規格選擇器軸名顯示成亂碼。
  修法：以 parent 的 `get_attributes()` 建 `sanitize_title(name) => name` 對照表，序列化時
  把 variation 的編碼 key 還原為原始規格名再輸出。**不用 `rawurldecode`**——sanitize_title
  對純中文可逆，但對含空格/英數/大寫的名稱不可逆（空格→`-`、轉小寫）會還原錯；taxonomy
  attribute 的 `pa_xxx` key 經此對照維持原樣。下游 ProductMapper / ProductImporter 自動受惠。
  （既有已匯入的壞資料由核心 YS CART v2.52.43 migration 一次性還原。）

## [0.7.2] - 2026-06-13 — 整備清理（公開 repo 衛生 + 註解鎖定）

無執行期行為變更。本版為售前複查後的整備：

### Changed

- **整合測試移除內部 staging 站名**：`tests/integration/` 4 支煙霧測試的檔名與套件 ID
  前綴原帶一個內部測試站名。本 repo 為公開下載用，已改為中性命名（檔名去除站名前綴、
  套件 ID 改 `wci-…`），並更新一處靜態測試註解。純命名調整，測試邏輯與涵蓋範圍不變。

### Notes

- **覆蓋模式金額權威性（以註解鎖定，非行為變更）**：覆蓋既有訂單時，訂單表頭金額
  （`subtotal` / `total` / `shipping_fee` / `discount` …）一律採套件 `mapOrder` 的值
  —— 即來源站（Woo）結算後、已含運費／折扣／稅的權威金額，並非品項單純加總。核心
  `YSOrder::add_item` 為純 INSERT、不回算表頭，故重建品項不會改動已寫入金額；此行為與
  建立路徑一致，**刻意不依品項重算**（重算會丟失運費／折扣／稅且造成兩路徑不一致）。

## [0.7.1] - 2026-06-13 — 回歸獨立 UI

### Changed

- **移除 v0.5.0 的條件式 YS CART 外框（YSAdminApp）包裹**：匯入工具是
  **獨立外掛** — 可在未啟用 YS CART 的網站使用、不屬於 YS CART 的後台選單，
  因此一律以自身獨立介面渲染，不再於 YS CART 站上載入其側欄／頂列外框。
  配合 YS CART core 2.52.31 將本頁列入 WP-native 排除清單（不載入 YS CSS、
  不套 takeover 樣式），新舊核心皆顯示一致的獨立 UI。

## [0.7.0] - 2026-06-13 — 中斷繼續、全部重試、跨站整合、訂單狀態選擇

### Added

- **中斷繼續**：精靈進度持久化於瀏覽器（步驟、結果、選項），開機自動偵測
  「上次中斷的進度＋未完成的精靈工作」並顯示繼續橫幅 —「繼續上次進度」會把
  未完成的批次工作接續跑完（同站匯出完成後自動接續匯入），「放棄並重新開始」
  會取消未完成工作並清除進度。工作本身原本就以 cursor 續跑，瀏覽器中斷不會
  遺失伺服器端進度。
- **全部重試（覆蓋／忽略已匯入）**：完成頁新增「全部重試」，可選擇
  - 忽略已匯入（`mode=skip`）：既有客戶／商品／訂單完全不更動，只補對應；
  - 覆蓋已匯入（`mode=overwrite`）：以套件資料更新既有資料 — 訂單會更新全部
    欄位（保留 YS 單號與原建單時間）並依套件重建品項，全程包在交易內。
  每個搬移步驟與手動模式上傳表單也都有同樣的覆蓋／忽略選項（預設忽略）。
- **跨站整合匯入**：明確支援依序匯入多個不同來源站的套件 — 訂單以
  `ys_ec_order_sources` 的「來源站指紋＋來源單號」辨識，不同站的同號訂單
  不會互相覆蓋（精靈與手動模式皆加上說明）。
- **訂單狀態選擇（預設全選）＋未對應詢問**：訂單匯入前自動掃描套件
  （新端點 `POST /packages/order-statuses`，串流統計各狀態筆數），列出
  狀態清單供勾選（預設全選）；WooCommerce 自訂狀態等**無法自動對應**的
  狀態會標示 ⚠ 並要求選擇要對應到哪個 YS CART 狀態（自訂對應經白名單驗證）。
  被取消勾選的狀態計為「狀態略過」，不算錯誤。精靈（同站／上傳）與手動模式
  上傳皆支援。

### Changed

- 精靈／手動建立的匯入工作現在一律明確帶 `mode`（預設 `skip`＝忽略已匯入）。
  直接呼叫 REST 且未帶 `mode` 的舊整合不受影響（維持原行為：訂單略過、商品更新）。

## [0.6.0] - 2026-06-12 — 精靈模式 & 手動模式

### Added

- **雙操作模式**，頁面頂部一鍵切換（選擇記憶於瀏覽器）：
  - **精靈模式（預設）** — 步驟式引導。依環境自動選擇流程：
    - **同站搬家**（Woo + YS CART 同站）：環境檢查 → SQL 備份（建議、可略過）→
      依「客戶 → 商品 → 訂單」順序逐項匯出＋直接匯入，每步即時進度條與
      成功/錯誤計數，完成後總結 + WooCommerce 停用提醒。已搬過的資料自動
      去重，可重複執行。
    - **匯出精靈**（來源站只有 Woo）：逐項打包 ZIP，完成頁附下載連結與
      下一步指引。
    - **匯入精靈**（目標站只有 YS CART）：備份 → 逐項上傳套件並匯入。
  - **手動模式** — 既有工程化介面原封保留：移轉能力、搬家指引、匯出/上傳
    匯入、**工作紀錄（LOG）**、錯誤檢視、**SQL 備份／還原（回溯）**。
  - 精靈執行的工作同樣寫入工作紀錄，隨時可切到手動模式查 LOG 或還原。
- 精靈同站匯入所需的 source fingerprint 由 PHP 端預先計算下發
  （`hash('sha256', home_url())`），避免 JS 端因子目錄/尾斜線差異算錯。

## [0.5.1] - 2026-06-12 — URL & slug migration guidance

### Added

- **「網址與商品代稱（slug）」搬家指引卡** on the admin page (server-rendered, no JS
  dependency). It explains that imports keep Woo slugs/SKUs verbatim, shows the
  resulting YS CART product URL base, and adapts to the live environment:
  - When **WooCommerce is still active**: warns that YS CART's `?product=` query
    parameter is hijacked by the WooCommerce product post type (old product page
    or 404), with a stronger warning when the YS CART product URL base collides
    with WooCommerce's product permalink base (YS rules win → every Woo product
    URL 404s). Includes a shortcut to the plugins page to deactivate WooCommerce
    after the migration is verified.
  - When **YS CART is present**: explains how to keep the original
    `/product/{slug}/` URLs after deactivating WooCommerce via 商店設定 → 功能模組
    → 商品網址前綴 (requires YS CART 2.52.29+), with a shortcut button. Detects
    the configurable base via `YSShopRoutingBootstrap::route_base()` when
    available and falls back to `shop` on older cores.
  - Always: reminder that category/tag/archive URLs are not auto-redirected
    (plan 301s separately).

## [0.5.0] - 2026-06-12 — Stability & UI hardening

Pre-sale review pass (priority: security > performance > function). No data-model
or REST-contract breaking changes; importing an existing 0.4.x package still works.

### Fixed — data integrity (Critical/High)

- **Per-record DB transactions.** Order import (order + items + map + source)
  and product/variant import (product + attributes + map, variant + map) are now
  wrapped in a single `START TRANSACTION` / `COMMIT` / `ROLLBACK` each
  (`src/Database/Transaction.php`). Previously a mid-record failure (e.g. item 3 of
  5) left the order row + partial items persisted with **no map/source row**, so a
  re-run created a **duplicate order**. Now any failure rolls the whole record back
  and a re-run cleanly creates it exactly once. Mirrors the core
  `YSProduct::duplicate` transaction pattern; safe against nesting because core
  `create`/`update`/`add_item` do not open their own transactions.
- **Variant/attribute idempotency.** The variant insert + map upsert are now
  atomic, closing the window where an insert succeeded but the map write failed,
  causing a re-run to insert a duplicate variant.
- **Product/variant images are sideloaded into the target media library.**
  New `src/YsCart/MediaSideloader.php` downloads each source image URL into the
  destination site, dedupes by URL hash via the `maps` table, and rewrites
  `image_url` / `gallery_urls` to local URLs. Previously the source-site URLs were
  stored verbatim, so every product image 404'd once the old WooCommerce site was
  decommissioned (the normal end of a migration). Best-effort: a failed download
  keeps the original URL and never aborts the record; runs inside no DB
  transaction (network I/O happens before the transaction). Can be disabled with
  the import option `sideload_images=false` (e.g. to deliberately keep hot-links).

### Fixed — validation

- **`entity` allowlist.** `createExportJob` / `createImportJob` now reject any
  entity other than `customers` / `products` / `orders` with a `400` `WP_Error`
  instead of silently creating a no-op job that self-completes.

### Changed — UI

- **Conditional YS CART chrome.** When the destination site has YS CART active,
  the admin page now renders inside the core `YSAdminApp` takeover shell (sidebar +
  top bar + `.ysca-*` design tokens) so it looks native in the buyer's YS CART
  admin, and the bespoke palette is harmonized to the core tokens. On an
  export-only site without YS CART it keeps the existing standalone `.wrap` shell —
  the plugin still has **no hard dependency** on YS CART.
- **Accurate progress bar** for single-stage imports (customers / orders):
  `total_count` is now seeded from the package manifest's entity count on the first
  batch, so the progress bar shows a real percentage instead of a placeholder.

### Notes

- Product import remains two-stage (products then variants); its progress bar still
  uses the approximate fallback rather than a single denominator.
- The legacy `direct` job type endpoint remains unimplemented (dispatch only handles
  `export` / `import`); slated for a future release or removal.
