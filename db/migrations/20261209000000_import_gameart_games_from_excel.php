<?php

use Phinx\Migration\AbstractMigration;

/**
 * 從 Excel 清單將 GameArt（GAS）遊戲匯入 game_extend / game / game_content
 *
 * 背景：GAS 無提供遊戲列表 API，改由 Excel 手動匯入。
 * 資料來源：✨2026 遊戲清單&素材鏈接✨.xlsx  工作表「🟢GameArt」
 * 遊戲數量：164 款（slot 150、tablegame 10、instant 4）
 */
class ImportGameArtGamesFromExcel extends AbstractMigration
{
    private function getGames(): array
    {
        // [code, name_en, name_tw, name_cn, org_data_json]
        return [
            ['Lunar_Rabbit', 'Lunar Rabbit', '月兔', '月兔', '{"order": 1, "game_type": "slot", "names": {"en": "Lunar Rabbit", "zh-TW": "月兔", "zh-CN": "月兔"}}'],
            ['Olympus_Majesty', 'Olympus Majesty', '奧林匹斯威嚴', '奥林匹斯威严', '{"order": 2, "game_type": "slot", "names": {"en": "Olympus Majesty", "zh-TW": "奧林匹斯威嚴", "zh-CN": "奥林匹斯威严"}}'],
            ['Santas_Factory', 'Santa\'s Factory', '聖誕老人的工廠', '圣诞老人的工厂', '{"order": 3, "game_type": "slot", "names": {"en": "Santa\'s Factory", "zh-TW": "聖誕老人的工廠", "zh-CN": "圣诞老人的工厂"}}'],
            ['Tales_of_Serpent_Maiden', 'Tales of Serpent Maiden', '蛇女傳說', '蛇女传说', '{"order": 4, "game_type": "slot", "names": {"en": "Tales of Serpent Maiden", "zh-TW": "蛇女傳說", "zh-CN": "蛇女传说"}}'],
            ['Ragnas_Rock', 'Ragna\'s Rock', '拉尼亞之石', '拉尼亚之石', '{"order": 5, "game_type": "slot", "names": {"en": "Ragna\'s Rock", "zh-TW": "拉尼亞之石", "zh-CN": "拉尼亚之石"}}'],
            ['Money_Farm_Megaways', 'Money Farm Megaways', '金錢農場多方位制勝', '金钱农场多方位制胜', '{"order": 6, "game_type": "slot", "names": {"en": "Money Farm Megaways", "zh-TW": "金錢農場多方位制勝", "zh-CN": "金钱农场多方位制胜"}}'],
            ['20_Briliant_Hot', '20 Briliant Hot', '超級熱力20', '超级热力20', '{"order": 7, "game_type": "slot", "names": {"en": "20 Briliant Hot", "zh-TW": "超級熱力20", "zh-CN": "超级热力20"}}'],
            ['Blackjack', 'Blackjack', '二十一點', '二十一点', '{"order": 8, "game_type": "tablegame", "names": {"en": "Blackjack", "zh-TW": "二十一點", "zh-CN": "二十一点"}}'],
            ['88_Riches', '88 Riches', '88發', '88发', '{"order": 9, "game_type": "slot", "names": {"en": "88 Riches", "zh-TW": "88發", "zh-CN": "88发"}}'],
            ['Piggy_Bjorn_Muspelheims_Treasure', 'Piggy Bjorn - Muspelheim\'s Treasure', '豬豬背巾 - 穆斯貝爾海姆的寶藏', '猪猪背巾 - 穆斯贝尔海姆的宝藏', '{"order": 10, "game_type": "slot", "names": {"en": "Piggy Bjorn - Muspelheim\'s Treasure", "zh-TW": "豬豬背巾 - 穆斯貝爾海姆的寶藏", "zh-CN": "猪猪背巾 - 穆斯贝尔海姆的宝藏"}}'],
            ['Awesome_7s', 'Awesome 7s', '驚奇 7', '惊奇 7', '{"order": 11, "game_type": "slot", "names": {"en": "Awesome 7s", "zh-TW": "驚奇 7", "zh-CN": "惊奇 7"}}'],
            ['Baccarat', 'Baccarat', '百家樂', '百家乐', '{"order": 12, "game_type": "tablegame", "names": {"en": "Baccarat", "zh-TW": "百家樂", "zh-CN": "百家乐"}}'],
            ['Lucky_Reefs', 'Lucky Reefs', '幸運礁石', '幸运礁石', '{"order": 13, "game_type": "slot", "names": {"en": "Lucky Reefs", "zh-TW": "幸運礁石", "zh-CN": "幸运礁石"}}'],
            ['European_roulette', 'European roulette', '歐式輪盤', '欧式轮盘', '{"order": 14, "game_type": "tablegame", "names": {"en": "European roulette", "zh-TW": "歐式輪盤", "zh-CN": "欧式轮盘"}}'],
            ['Blackjack_Gold', 'Blackjack Gold', '黃金二十一點', '黄金二十一点', '{"order": 15, "game_type": "tablegame", "names": {"en": "Blackjack Gold", "zh-TW": "黃金二十一點", "zh-CN": "黄金二十一点"}}'],
            ['Battle_for_Atlantis', 'Battle for Atlantis', '亞特蘭提斯之戰', '亚特兰蒂斯之战', '{"order": 16, "game_type": "slot", "names": {"en": "Battle for Atlantis", "zh-TW": "亞特蘭提斯之戰", "zh-CN": "亚特兰蒂斯之战"}}'],
            ['Blackjack_Multipliers', 'Blackjack Multipliers', '倍數二十一點', '倍数二十一点', '{"order": 17, "game_type": "tablegame", "names": {"en": "Blackjack Multipliers", "zh-TW": "倍數二十一點", "zh-CN": "倍数二十一点"}}'],
            ['Frozen_Joker', 'Frozen Joker', '冰雪小丑', '冰雪小丑', '{"order": 18, "game_type": "slot", "names": {"en": "Frozen Joker", "zh-TW": "冰雪小丑", "zh-CN": "冰雪小丑"}}'],
            ['Luxor_Secrets_Holdn_Win', 'Luxor Secrets Hold\'n Win', '盧克索秘寶Hold\'n Win', '卢克索秘宝Hold\'n Win', '{"order": 19, "game_type": "slot", "names": {"en": "Luxor Secrets Hold\'n Win", "zh-TW": "盧克索秘寶Hold\'n Win", "zh-CN": "卢克索秘宝Hold\'n Win"}}'],
            ['Midgards_Fortune_Megaway', 'Midgard’s Fortune Megaways™', '米德加爾德的財富Megaway™', '米德加尔德的财富Megaway™', '{"order": 20, "game_type": "slot", "names": {"en": "Midgard’s Fortune Megaways™", "zh-TW": "米德加爾德的財富Megaway™", "zh-CN": "米德加尔德的财富Megaway™"}}'],
            ['Atlantis_World', 'Atlantis World', '亞特蘭提斯王國', '亚特兰蒂斯王国', '{"order": 21, "game_type": "slot", "names": {"en": "Atlantis World", "zh-TW": "亞特蘭提斯王國", "zh-CN": "亚特兰蒂斯王国"}}'],
            ['Great_Buffalo_Megaways', 'Great Buffalo Megaways', '巨牛Megaways', '巨牛Megaways', '{"order": 22, "game_type": "slot", "names": {"en": "Great Buffalo Megaways", "zh-TW": "巨牛Megaways", "zh-CN": "巨牛Megaways"}}'],
            ['Piggy_Bjorn_2_Winter_is_Coming', 'Piggy Bjorn 2 - Winter is Coming', '豬俠比約恩 2：凜冬將至', '猪侠比约恩 2：凛冬将至', '{"order": 23, "game_type": "slot", "names": {"en": "Piggy Bjorn 2 - Winter is Coming", "zh-TW": "豬俠比約恩 2：凜冬將至", "zh-CN": "猪侠比约恩 2：凛冬将至"}}'],
            ['Jungle_Rave', 'Jungle Rave', '叢林狂歡', '丛林狂欢', '{"order": 24, "game_type": "slot", "names": {"en": "Jungle Rave", "zh-TW": "叢林狂歡", "zh-CN": "丛林狂欢"}}'],
            ['100_Lucky_Sevens', '100 Lucky Sevens', '100幸運7', '100幸运7', '{"order": 25, "game_type": "slot", "names": {"en": "100 Lucky Sevens", "zh-TW": "100幸運7", "zh-CN": "100幸运7"}}'],
            ['Plinko', 'Plinko', '普林科', '普林科', '{"order": 26, "game_type": "instant", "names": {"en": "Plinko", "zh-TW": "普林科", "zh-CN": "普林科"}}'],
            ['Joan_of_Arc', 'Joan of Arc', '聖女貞德', '圣女贞德', '{"order": 27, "game_type": "slot", "names": {"en": "Joan of Arc", "zh-TW": "聖女貞德", "zh-CN": "圣女贞德"}}'],
            ['40_Super_Blazing_Sevens', '40 Super Blazing Sevens', '40個超級火爆七', '40个超级火爆七', '{"order": 28, "game_type": "slot", "names": {"en": "40 Super Blazing Sevens", "zh-TW": "40個超級火爆七", "zh-CN": "40个超级火爆七"}}'],
            ['Backstreet_Mayhem', 'Backstreet Mayhem', '街頭暴動', '街头暴动', '{"order": 29, "game_type": "slot", "names": {"en": "Backstreet Mayhem", "zh-TW": "街頭暴動", "zh-CN": "街头暴动"}}'],
            ['Kitty_Twins', 'Kitty Twins', '雙胞胎貓咪', '双胞胎猫咪', '{"order": 30, "game_type": "slot", "names": {"en": "Kitty Twins", "zh-TW": "雙胞胎貓咪", "zh-CN": "双胞胎猫咪"}}'],
            ['Cleopatra', 'Cleopatra', '埃及豔后的珠寶', '埃及艳后的珠宝', '{"order": 31, "game_type": "slot", "names": {"en": "Cleopatra", "zh-TW": "埃及豔后的珠寶", "zh-CN": "埃及艳后的珠宝"}}'],
            ['More_Cash', 'More Cash', '財源滾滾', '财源滚滚', '{"order": 32, "game_type": "slot", "names": {"en": "More Cash", "zh-TW": "財源滾滾", "zh-CN": "财源滚滚"}}'],
            ['Money_Farm', 'Money Farm', '種錢得錢', '种钱得钱', '{"order": 33, "game_type": "slot", "names": {"en": "Money Farm", "zh-TW": "種錢得錢", "zh-CN": "种钱得钱"}}'],
            ['Dragon_Lady', 'Dragon Lady', '龍女', '龙女', '{"order": 34, "game_type": "slot", "names": {"en": "Dragon Lady", "zh-TW": "龍女", "zh-CN": "龙女"}}'],
            ['Royal_Gems', 'Royal Gems', '皇家寶石', '皇家宝石', '{"order": 35, "game_type": "slot", "names": {"en": "Royal Gems", "zh-TW": "皇家寶石", "zh-CN": "皇家宝石"}}'],
            ['Storming_Flame', 'Storming Flame', '火焰風暴', '火焰风暴', '{"order": 36, "game_type": "slot", "names": {"en": "Storming Flame", "zh-TW": "火焰風暴", "zh-CN": "火焰风暴"}}'],
            ['Caligula', 'Caligula', '卡莉古拉', '卡里古拉', '{"order": 37, "game_type": "slot", "names": {"en": "Caligula", "zh-TW": "卡莉古拉", "zh-CN": "卡里古拉"}}'],
            ['Golden_Dragon', 'Golden Dragon', '金龍', '金龙', '{"order": 38, "game_type": "slot", "names": {"en": "Golden Dragon", "zh-TW": "金龍", "zh-CN": "金龙"}}'],
            ['Three_Kings', 'Three Kings', '福祿壽三神', '福禄寿三神', '{"order": 39, "game_type": "slot", "names": {"en": "Three Kings", "zh-TW": "福祿壽三神", "zh-CN": "福禄寿三神"}}'],
            ['Texas_Rangers_Reward', 'Texas Rangers Reward', '德州騎警的犒賞', '德州骑警的犒赏', '{"order": 40, "game_type": "slot", "names": {"en": "Texas Rangers Reward", "zh-TW": "德州騎警的犒賞", "zh-CN": "德州骑警的犒赏"}}'],
            ['Money_Farm_2', 'Money Farm 2', '種錢得錢2', '种钱得钱2', '{"order": 41, "game_type": "slot", "names": {"en": "Money Farm 2", "zh-TW": "種錢得錢2", "zh-CN": "种钱得钱2"}}'],
            ['Tiger_Heart', 'Tiger Heart', '老虎的心', '老虎的心', '{"order": 42, "game_type": "slot", "names": {"en": "Tiger Heart", "zh-TW": "老虎的心", "zh-CN": "老虎的心"}}'],
            ['Castle_Blood', 'Castle Blood', '城堡之血', '城堡之血', '{"order": 43, "game_type": "slot", "names": {"en": "Castle Blood", "zh-TW": "城堡之血", "zh-CN": "城堡之血"}}'],
            ['Emperors_Wealth', 'Emperors Wealth', '皇帝的財富', '皇帝的财富', '{"order": 44, "game_type": "slot", "names": {"en": "Emperors Wealth", "zh-TW": "皇帝的財富", "zh-CN": "皇帝的财富"}}'],
            ['Chinese_Zodiac', 'Chinese Zodiac', '十二生肖', '十二生肖', '{"order": 45, "game_type": "slot", "names": {"en": "Chinese Zodiac", "zh-TW": "十二生肖", "zh-CN": "十二生肖"}}'],
            ['Night_At_Ktv', 'Night at KTV', 'KTV之夜', 'KTV之夜', '{"order": 46, "game_type": "slot", "names": {"en": "Night at KTV", "zh-TW": "KTV之夜", "zh-CN": "KTV之夜"}}'],
            ['Circus_Of_Horror', 'Circus of Horror', '恐怖馬戲團', '恐怖马戏团', '{"order": 47, "game_type": "slot", "names": {"en": "Circus of Horror", "zh-TW": "恐怖馬戲團", "zh-CN": "恐怖马戏团"}}'],
            ['Peters_Universe', 'Peter\'s Universe', '彼得的宇宙', '彼得的宇宙', '{"order": 48, "game_type": "slot", "names": {"en": "Peter\'s Universe", "zh-TW": "彼得的宇宙", "zh-CN": "彼得的宇宙"}}'],
            ['Azrabah_Wishes', 'Azrabah Wishes', '阿拉巴的祝愿', '阿拉巴的祝愿', '{"order": 49, "game_type": "slot", "names": {"en": "Azrabah Wishes", "zh-TW": "阿拉巴的祝愿", "zh-CN": "阿拉巴的祝愿"}}'],
            ['Book_Of_Oziris', 'Book of Oziris', '歐西里斯之書', '奥西里斯之书', '{"order": 50, "game_type": "slot", "names": {"en": "Book of Oziris", "zh-TW": "歐西里斯之書", "zh-CN": "奥西里斯之书"}}'],
            ['Chili_Quest', 'Chili Quest', '尋找辣椒', '寻找辣椒', '{"order": 51, "game_type": "slot", "names": {"en": "Chili Quest", "zh-TW": "尋找辣椒", "zh-CN": "寻找辣椒"}}'],
            ['Dragon_Whisperer', 'Dragon Whisperer', '龍語者', '龙语者', '{"order": 52, "game_type": "slot", "names": {"en": "Dragon Whisperer", "zh-TW": "龍語者", "zh-CN": "龙语者"}}'],
            ['Lucky_Coins', 'Lucky Coins', '幸運金幣', '幸运金币', '{"order": 53, "game_type": "slot", "names": {"en": "Lucky Coins", "zh-TW": "幸運金幣", "zh-CN": "幸运金币"}}'],
            ['Norns_Fate', 'Norns\' Fate', '諾倫的命運', '诺伦的命运', '{"order": 54, "game_type": "slot", "names": {"en": "Norns\' Fate", "zh-TW": "諾倫的命運", "zh-CN": "诺伦的命运"}}'],
            ['Wolf_Hunt', 'Wolf Hunt', '捕獵狼', '捕猎狼', '{"order": 55, "game_type": "slot", "names": {"en": "Wolf Hunt", "zh-TW": "捕獵狼", "zh-CN": "捕猎狼"}}'],
            ['Dawn_Of_Olympus', 'Dawn of Olympus', '奧林匹斯黎明', '奥林匹斯黎明', '{"order": 56, "game_type": "slot", "names": {"en": "Dawn of Olympus", "zh-TW": "奧林匹斯黎明", "zh-CN": "奥林匹斯黎明"}}'],
            ['Apocalypse_Quest', 'Apocalypse Quest', '絕地啟示錄', '绝地启示录', '{"order": 57, "game_type": "slot", "names": {"en": "Apocalypse Quest", "zh-TW": "絕地啟示錄", "zh-CN": "绝地启示录"}}'],
            ['Piggy_Holmes', 'Piggy Holmes', '小豬霍姆斯', '小猪霍姆斯', '{"order": 58, "game_type": "slot", "names": {"en": "Piggy Holmes", "zh-TW": "小豬霍姆斯", "zh-CN": "小猪霍姆斯"}}'],
            ['Rosh_Immortality_Cube_Megaways', 'Rosh Immortality Cube Megaways™', '羅斯坦不朽立方', '罗斯坦不朽立方', '{"order": 59, "game_type": "slot", "names": {"en": "Rosh Immortality Cube Megaways™", "zh-TW": "羅斯坦不朽立方", "zh-CN": "罗斯坦不朽立方"}}'],
            ['African_Sunset_2', 'African Sunset 2', '非洲日落2', '非洲日落2', '{"order": 60, "game_type": "slot", "names": {"en": "African Sunset 2", "zh-TW": "非洲日落2", "zh-CN": "非洲日落2"}}'],
            ['Hawaiian_Christmas', 'Hawaiian Christmas', '夏威夷聖誕節', '夏威夷圣诞节', '{"order": 61, "game_type": "slot", "names": {"en": "Hawaiian Christmas", "zh-TW": "夏威夷聖誕節", "zh-CN": "夏威夷圣诞节"}}'],
            ['Mariachi_Fiesta', 'Mariachi Fiesta', '墨西哥流浪樂隊嘉年華', '墨西哥流浪乐队嘉年华', '{"order": 62, "game_type": "slot", "names": {"en": "Mariachi Fiesta", "zh-TW": "墨西哥流浪樂隊嘉年華", "zh-CN": "墨西哥流浪乐队嘉年华"}}'],
            ['Nefertitis_Nile', 'Nefertiti\'s Nile', '奈費爾提蒂的尼羅河', '奈费尔提蒂的尼罗河', '{"order": 63, "game_type": "slot", "names": {"en": "Nefertiti\'s Nile", "zh-TW": "奈費爾提蒂的尼羅河", "zh-CN": "奈费尔提蒂的尼罗河"}}'],
            ['Ali_Babas_Riches', 'Ali Baba\'s Riches', '阿里巴巴的財富', '阿里巴巴的财富', '{"order": 64, "game_type": "slot", "names": {"en": "Ali Baba\'s Riches", "zh-TW": "阿里巴巴的財富", "zh-CN": "阿里巴巴的财富"}}'],
            ['Dolphins_Dream', 'Dolphin\'s Dream', '海豚的夢想', '海豚的梦想', '{"order": 65, "game_type": "slot", "names": {"en": "Dolphin\'s Dream", "zh-TW": "海豚的夢想", "zh-CN": "海豚的梦想"}}'],
            ['Sushi_Yatta', 'Sushi Yatta', '壽司市田', '寿司一田', '{"order": 66, "game_type": "slot", "names": {"en": "Sushi Yatta", "zh-TW": "壽司市田", "zh-CN": "寿司一田"}}'],
            ['Summer_Jam', 'Summer Jam', '夏日音浪', '夏日音浪', '{"order": 67, "game_type": "slot", "names": {"en": "Summer Jam", "zh-TW": "夏日音浪", "zh-CN": "夏日音浪"}}'],
            ['Dynamite_Fruits', 'Dynamite Fruits', '水果炸彈', '水果炸弹', '{"order": 68, "game_type": "slot", "names": {"en": "Dynamite Fruits", "zh-TW": "水果炸彈", "zh-CN": "水果炸弹"}}'],
            ['Hollywoof', 'Hollywoof', '好萊塢', '好莱坞', '{"order": 69, "game_type": "slot", "names": {"en": "Hollywoof", "zh-TW": "好萊塢", "zh-CN": "好莱坞"}}'],
            ['Super_Heated_7S', 'Super Heated 7s', '超幸運七', '超级幸运七', '{"order": 70, "game_type": "slot", "names": {"en": "Super Heated 7s", "zh-TW": "超幸運七", "zh-CN": "超级幸运七"}}'],
            ['Spooky_Graves', 'Spooky Graves', '陰森森墳墓', '阴森森坟墓', '{"order": 71, "game_type": "slot", "names": {"en": "Spooky Graves", "zh-TW": "陰森森墳墓", "zh-CN": "阴森森坟墓"}}'],
            ['Hot_Fruit_Delights', 'Hot Fruit Delights', '超級水果遊戲', '超级水果游戏', '{"order": 72, "game_type": "slot", "names": {"en": "Hot Fruit Delights", "zh-TW": "超級水果遊戲", "zh-CN": "超级水果游戏"}}'],
            ['Caribbean_Stud_Poker', 'Caribbean Stud Poker', '加勒比海撲克', '加勒比海扑克', '{"order": 73, "game_type": "tablegame", "names": {"en": "Caribbean Stud Poker", "zh-TW": "加勒比海撲克", "zh-CN": "加勒比海扑克"}}'],
            ['Xtreme_Hot', 'Xtreme Hot', '超火遊戲', '超火游戏', '{"order": 74, "game_type": "slot", "names": {"en": "Xtreme Hot", "zh-TW": "超火遊戲", "zh-CN": "超火游戏"}}'],
            ['Video_Poker', 'Video Poker', '視訊撲克', '视频扑克', '{"order": 75, "game_type": "tablegame", "names": {"en": "Video Poker", "zh-TW": "視訊撲克", "zh-CN": "视频扑克"}}'],
            ['Book_Of_Cupigs', 'Book of Cupigs', '丘比特小豬之書', '丘比特小猪之书', '{"order": 76, "game_type": "slot", "names": {"en": "Book of Cupigs", "zh-TW": "丘比特小豬之書", "zh-CN": "丘比特小猪之书"}}'],
            ['Diamond_Magic', 'Diamond Magic', '鑽石魔法', '钻石魔法', '{"order": 77, "game_type": "slot", "names": {"en": "Diamond Magic", "zh-TW": "鑽石魔法", "zh-CN": "钻石魔法"}}'],
            ['20_Hot_Fruit_Delights', '20 Hot Fruit Delights', '20 種熱水果美食', '20 种热水果美食', '{"order": 78, "game_type": "slot", "names": {"en": "20 Hot Fruit Delights", "zh-TW": "20 種熱水果美食", "zh-CN": "20 种热水果美食"}}'],
            ['40_Super_Heated_Sevens', '40 Super Heated Sevens', '40 超幸運七', '40 超级幸运七', '{"order": 79, "game_type": "slot", "names": {"en": "40 Super Heated Sevens", "zh-TW": "40 超幸運七", "zh-CN": "40 超级幸运七"}}'],
            ['Dynamite_Fruits_Deluxe', 'Dynamite Fruits Deluxe', '豪華炸藥水果', '豪华炸药水果', '{"order": 80, "game_type": "slot", "names": {"en": "Dynamite Fruits Deluxe", "zh-TW": "豪華炸藥水果", "zh-CN": "豪华炸药水果"}}'],
            ['Angry_Dogs', 'Angry Dogs', '憤怒的狗', '愤怒的狗', '{"order": 81, "game_type": "slot", "names": {"en": "Angry Dogs", "zh-TW": "憤怒的狗", "zh-CN": "愤怒的狗"}}'],
            ['Striking_Joker', 'Striking Joker', '驚恐小丑', '惊恐小丑', '{"order": 82, "game_type": "slot", "names": {"en": "Striking Joker", "zh-TW": "驚恐小丑", "zh-CN": "惊恐小丑"}}'],
            ['Buffaloes_Duel', 'Buffaloes Duel', '水牛對決', '水牛对决', '{"order": 83, "game_type": "slot", "names": {"en": "Buffaloes Duel", "zh-TW": "水牛對決", "zh-CN": "水牛对决"}}'],
            ['Book_Of_Museum', 'Book of Museum', '博物館之書', '博物馆之书', '{"order": 84, "game_type": "slot", "names": {"en": "Book of Museum", "zh-TW": "博物館之書", "zh-CN": "博物馆之书"}}'],
            ['7S_And_Diamonds', '7s and Diamonds', '7 與鑽石', '7 与钻石', '{"order": 85, "game_type": "slot", "names": {"en": "7s and Diamonds", "zh-TW": "7 與鑽石", "zh-CN": "7 与钻石"}}'],
            ['Xtreme_Summer_Hot', 'Xtreme Summer Hot', '狂熱夏日', '狂热夏日', '{"order": 86, "game_type": "slot", "names": {"en": "Xtreme Summer Hot", "zh-TW": "狂熱夏日", "zh-CN": "狂热夏日"}}'],
            ['Surfin_Joker', 'Surfin\' Joker', '狂浪小丑', '狂浪小丑', '{"order": 87, "game_type": "slot", "names": {"en": "Surfin\' Joker", "zh-TW": "狂浪小丑", "zh-CN": "狂浪小丑"}}'],
            ['Wild_Wild_Fruit', 'Wild Wild Fruit', '水果狂歡', '水果狂欢', '{"order": 88, "game_type": "slot", "names": {"en": "Wild Wild Fruit", "zh-TW": "水果狂歡", "zh-CN": "水果狂欢"}}'],
            ['Blackjack_Side_Bets', 'Blackjack - Side Bets', '二十一點：邊注', '二十一点：边注', '{"order": 89, "game_type": "tablegame", "names": {"en": "Blackjack - Side Bets", "zh-TW": "二十一點：邊注", "zh-CN": "二十一点：边注"}}'],
            ['Wild_Marmalade', 'Wild Marmalade', '橘子果醬盛宴', '橘子果酱盛宴', '{"order": 90, "game_type": "slot", "names": {"en": "Wild Marmalade", "zh-TW": "橘子果醬盛宴", "zh-CN": "橘子果酱盛宴"}}'],
            ['Aladdins_Quest', 'Aladdin\'s Quest', '阿拉丁的任務', '阿拉丁的任务', '{"order": 91, "game_type": "slot", "names": {"en": "Aladdin\'s Quest", "zh-TW": "阿拉丁的任務", "zh-CN": "阿拉丁的任务"}}'],
            ['Diamond_Magic_Deluxe', 'Diamond Magic Deluxe', '魔法鑽石豪華版', '魔法钻石豪华版', '{"order": 92, "game_type": "slot", "names": {"en": "Diamond Magic Deluxe", "zh-TW": "魔法鑽石豪華版", "zh-CN": "魔法钻石豪华版"}}'],
            ['Jingle_Jokers', 'Jingle Jokers', '叮噹小丑', '叮当小丑', '{"order": 93, "game_type": "slot", "names": {"en": "Jingle Jokers", "zh-TW": "叮噹小丑", "zh-CN": "叮当小丑"}}'],
            ['Pirates_Pearl_Megaways', 'Pirate\'s Pearl Megaways', '海盜珍珠多方位制勝', '海盗珍珠多方位制胜', '{"order": 94, "game_type": "slot", "names": {"en": "Pirate\'s Pearl Megaways", "zh-TW": "海盜珍珠多方位制勝", "zh-CN": "海盗珍珠多方位制胜"}}'],
            ['Buffalo_Sunset', 'Buffalo Sunset', '布法羅日落', '布法罗日落', '{"order": 95, "game_type": "slot", "names": {"en": "Buffalo Sunset", "zh-TW": "布法羅日落", "zh-CN": "布法罗日落"}}'],
            ['Angry_Dragons', 'Angry Dragons', '憤怒之龍', '愤怒之龙', '{"order": 96, "game_type": "slot", "names": {"en": "Angry Dragons", "zh-TW": "憤怒之龍", "zh-CN": "愤怒之龙"}}'],
            ['Gems_Elevator', 'Gems Elevator', '寶石升降機', '宝石升降机', '{"order": 97, "game_type": "slot", "names": {"en": "Gems Elevator", "zh-TW": "寶石升降機", "zh-CN": "宝石升降机"}}'],
            ['Kukulkans_Queen', 'Kukulkan’s Queen', '庫庫爾坎的女王', '库库尔坎的女王', '{"order": 98, "game_type": "slot", "names": {"en": "Kukulkan’s Queen", "zh-TW": "庫庫爾坎的女王", "zh-CN": "库库尔坎的女王"}}'],
            ['40_Lucky_Sevens', '40 Lucky Sevens', '40個幸運七', '40个幸运七', '{"order": 99, "game_type": "slot", "names": {"en": "40 Lucky Sevens", "zh-TW": "40個幸運七", "zh-CN": "40个幸运七"}}'],
            ['Pixel_Invaders', 'Pixel Invaders', '像素入侵者', '像素入侵者', '{"order": 100, "game_type": "slot", "names": {"en": "Pixel Invaders", "zh-TW": "像素入侵者", "zh-CN": "像素入侵者"}}'],
            ['Safari_Gems', 'Safari Gems', '尋寶', '猎逐宝石', '{"order": 101, "game_type": "slot", "names": {"en": "Safari Gems", "zh-TW": "尋寶", "zh-CN": "猎逐宝石"}}'],
            ['Lucky_Fruits_Diamonds', 'Lucky Fruits & Diamonds', '幸運水果和鑽石', '幸运水果和钻石', '{"order": 102, "game_type": "slot", "names": {"en": "Lucky Fruits & Diamonds", "zh-TW": "幸運水果和鑽石", "zh-CN": "幸运水果和钻石"}}'],
            ['Raiders_Of_The_Lost_Book', 'Raiders of the Lost Book', '奪寶奇兵', '夺宝奇兵', '{"order": 103, "game_type": "slot", "names": {"en": "Raiders of the Lost Book", "zh-TW": "奪寶奇兵", "zh-CN": "夺宝奇兵"}}'],
            ['Greek_Pantheon_Megaways', 'Greek Pantheon Megaways', '希臘神殿Megaways', '希腊神庙Megaways', '{"order": 104, "game_type": "slot", "names": {"en": "Greek Pantheon Megaways", "zh-TW": "希臘神殿Megaways", "zh-CN": "希腊神庙Megaways"}}'],
            ['Halloween_Farm', 'Halloween Farm', '萬聖節農場', '万圣节农场', '{"order": 105, "game_type": "slot", "names": {"en": "Halloween Farm", "zh-TW": "萬聖節農場", "zh-CN": "万圣节农场"}}'],
            ['Fates_Fury', 'Fate\'s Fury', '命運之怒', '命运之怒', '{"order": 106, "game_type": "slot", "names": {"en": "Fate\'s Fury", "zh-TW": "命運之怒", "zh-CN": "命运之怒"}}'],
            ['10_Lucky_Sevens', '10 Lucky Sevens', '10個幸運七', '10个幸运七', '{"order": 107, "game_type": "slot", "names": {"en": "10 Lucky Sevens", "zh-TW": "10個幸運七", "zh-CN": "10个幸运七"}}'],
            ['Candy_Trouble', 'Candy Trouble', '糖果的煩惱', '糖果的烦恼', '{"order": 108, "game_type": "slot", "names": {"en": "Candy Trouble", "zh-TW": "糖果的煩惱", "zh-CN": "糖果的烦恼"}}'],
            ['x_mass_express', 'x-mass express', '聖誕快車', '圣诞快车', '{"order": 109, "game_type": "slot", "names": {"en": "x-mass express", "zh-TW": "聖誕快車", "zh-CN": "圣诞快车"}}'],
            ['5_Lucky_Sevens', '5 Lucky Sevens', '5個幸運七', '5个幸运七', '{"order": 110, "game_type": "slot", "names": {"en": "5 Lucky Sevens", "zh-TW": "5個幸運七", "zh-CN": "5个幸运七"}}'],
            ['20_Super_Sevens', '20 Super Sevens', '20超級七', '20超级七', '{"order": 111, "game_type": "slot", "names": {"en": "20 Super Sevens", "zh-TW": "20超級七", "zh-CN": "20超级七"}}'],
            ['7S_Fury_20', '7s Fury 20', '20狂怒七', '20狂怒七', '{"order": 112, "game_type": "slot", "names": {"en": "7s Fury 20", "zh-TW": "20狂怒七", "zh-CN": "20狂怒七"}}'],
            ['Golden_Furong', 'Golden Furong', '金芙蓉', '金芙蓉', '{"order": 113, "game_type": "slot", "names": {"en": "Golden Furong", "zh-TW": "金芙蓉", "zh-CN": "金芙蓉"}}'],
            ['Dragon_King_Megaways', 'Dragon King Megaways', '龍王Megaways', '龙王Megaways', '{"order": 114, "game_type": "slot", "names": {"en": "Dragon King Megaways", "zh-TW": "龍王Megaways", "zh-CN": "龙王Megaways"}}'],
            ['Big_Fruit_Show', 'Big Fruit Show', '大型水果秀', '大型水果秀', '{"order": 115, "game_type": "slot", "names": {"en": "Big Fruit Show", "zh-TW": "大型水果秀", "zh-CN": "大型水果秀"}}'],
            ['Great_Buffalo_Holdn_Win', 'Great Buffalo Hold\'n Win', '巨牛Hold\'n Win', '巨牛Hold\'n Win', '{"order": 116, "game_type": "slot", "names": {"en": "Great Buffalo Hold\'n Win", "zh-TW": "巨牛Hold\'n Win", "zh-CN": "巨牛Hold\'n Win"}}'],
            ['Hot_Glowing_Fruits', 'Hot Glowing Fruits', '熱力四射水果', '热力四射水果', '{"order": 117, "game_type": "slot", "names": {"en": "Hot Glowing Fruits", "zh-TW": "熱力四射水果", "zh-CN": "热力四射水果"}}'],
            ['Clover_Goes_Wild', 'Clover Goes Wild', '三葉草狂歡', '三叶草狂欢', '{"order": 118, "game_type": "slot", "names": {"en": "Clover Goes Wild", "zh-TW": "三葉草狂歡", "zh-CN": "三叶草狂欢"}}'],
            ['20_Hot_Super_Fruits', '20 Hot Super Fruits', '20個超級熱水果', '20个超级热力水果', '{"order": 119, "game_type": "slot", "names": {"en": "20 Hot Super Fruits", "zh-TW": "20個超級熱水果", "zh-CN": "20个超级热力水果"}}'],
            ['7S_Fury_40', '7s Fury 40', '40狂怒七', '40狂怒七', '{"order": 120, "game_type": "slot", "names": {"en": "7s Fury 40", "zh-TW": "40狂怒七", "zh-CN": "40狂怒七"}}'],
            ['Vulcano_Roulette', 'Vulcano Roulette', '火山輪盤', '火山轮盘', '{"order": 121, "game_type": "tablegame", "names": {"en": "Vulcano Roulette", "zh-TW": "火山輪盤", "zh-CN": "火山轮盘"}}'],
            ['Jaguar_Riches', 'Jaguar Riches', '美洲豹財富', '美洲豹财富', '{"order": 122, "game_type": "slot", "names": {"en": "Jaguar Riches", "zh-TW": "美洲豹財富", "zh-CN": "美洲豹财富"}}'],
            ['Lucky_Pups', 'Lucky Pups', '幸運小狗', '幸运小狗', '{"order": 123, "game_type": "slot", "names": {"en": "Lucky Pups", "zh-TW": "幸運小狗", "zh-CN": "幸运小狗"}}'],
            ['One_Hand_Blackjack', 'One hand Blackjack', '單手二十一點', '单手二十一点', '{"order": 124, "game_type": "tablegame", "names": {"en": "One hand Blackjack", "zh-TW": "單手二十一點", "zh-CN": "单手二十一点"}}'],
            ['Safari_Cubs_Go_Wild', 'Safari Cubs Go Wild', '幼獸狩獵狂歡', '幼兽狩猎狂欢', '{"order": 125, "game_type": "slot", "names": {"en": "Safari Cubs Go Wild", "zh-TW": "幼獸狩獵狂歡", "zh-CN": "幼兽狩猎狂欢"}}'],
            ['Jazz_Jam_Jackpots', 'Jazz Jam Jackpots', '爵士盛宴頭獎', '爵士盛宴头奖', '{"order": 126, "game_type": "slot", "names": {"en": "Jazz Jam Jackpots", "zh-TW": "爵士盛宴頭獎", "zh-CN": "爵士盛宴头奖"}}'],
            ['Tractor_Frenzy_40', 'Tractor Frenzy 40', '瘋狂拖拉機40', '疯狂拖拉机40', '{"order": 127, "game_type": "slot", "names": {"en": "Tractor Frenzy 40", "zh-TW": "瘋狂拖拉機40", "zh-CN": "疯狂拖拉机40"}}'],
            ['Ultra_Cluster_Kingdom', 'Ultra Cluster Kingdom', '終極集群王國', '终极集群王国', '{"order": 128, "game_type": "slot", "names": {"en": "Ultra Cluster Kingdom", "zh-TW": "終極集群王國", "zh-CN": "终极集群王国"}}'],
            ['Mega_Wild_Spin', 'Mega Wild Spin', '超狂野旋轉', '超狂野旋转', '{"order": 129, "game_type": "slot", "names": {"en": "Mega Wild Spin", "zh-TW": "超狂野旋轉", "zh-CN": "超狂野旋转"}}'],
            ['Lucky_Loser', 'Lucky Loser', '幸運敗者', '幸运败者', '{"order": 130, "game_type": "slot", "names": {"en": "Lucky Loser", "zh-TW": "幸運敗者", "zh-CN": "幸运败者"}}'],
            ['Candy_Treats', 'Candy Treats', '糖果盛宴', '糖果盛宴', '{"order": 131, "game_type": "slot", "names": {"en": "Candy Treats", "zh-TW": "糖果盛宴", "zh-CN": "糖果盛宴"}}'],
            ['Santas_Downfall', 'Santa\'s Downfall', '聖誕老人的危機', '圣诞老人的危机', '{"order": 132, "game_type": "slot", "names": {"en": "Santa\'s Downfall", "zh-TW": "聖誕老人的危機", "zh-CN": "圣诞老人的危机"}}'],
            ['Totem_Token', 'Totem Token', '圖騰秘寶', '图腾秘宝', '{"order": 133, "game_type": "slot", "names": {"en": "Totem Token", "zh-TW": "圖騰秘寶", "zh-CN": "图腾秘宝"}}'],
            ['Empire_Of_Wealth', 'Empire of Wealth', '財富帝國', '财富帝国', '{"order": 134, "game_type": "slot", "names": {"en": "Empire of Wealth", "zh-TW": "財富帝國", "zh-CN": "财富帝国"}}'],
            ['The_Way_Of_The_Dead', 'The Way of the Dead', '亡靈之道', '亡灵之道', '{"order": 135, "game_type": "slot", "names": {"en": "The Way of the Dead", "zh-TW": "亡靈之道", "zh-CN": "亡灵之道"}}'],
            ['Broken_Ballerina', 'Broken Ballerina', '破碎的芭蕾舞女', '破碎的芭蕾舞女', '{"order": 136, "game_type": "slot", "names": {"en": "Broken Ballerina", "zh-TW": "破碎的芭蕾舞女", "zh-CN": "破碎的芭蕾舞女"}}'],
            ['O_Really_Lucky', 'O’Really Lucky', '歐，真的好幸運', '欧，真的好幸运', '{"order": 137, "game_type": "slot", "names": {"en": "O’Really Lucky", "zh-TW": "歐，真的好幸運", "zh-CN": "欧，真的好幸运"}}'],
            ['Electric_Power_Play', 'Electric Power Play', '電力遊戲', '电力游戏', '{"order": 138, "game_type": "slot", "names": {"en": "Electric Power Play", "zh-TW": "電力遊戲", "zh-CN": "电力游戏"}}'],
            ['Helluva_Slot', 'Helluva Slot', '狂爆拉霸', '狂爆拉霸', '{"order": 139, "game_type": "slot", "names": {"en": "Helluva Slot", "zh-TW": "狂爆拉霸", "zh-CN": "狂爆拉霸"}}'],
            ['Witchs_Candy_Quest_Megaways', 'Witch’s Candy Quest Megaways™', '魔女的糖果之旅MEGAWAYS™', '魔女的糖果之旅MEGAWAYS™', '{"order": 140, "game_type": "slot", "names": {"en": "Witch’s Candy Quest Megaways™", "zh-TW": "魔女的糖果之旅MEGAWAYS™", "zh-CN": "魔女的糖果之旅MEGAWAYS™"}}'],
            ['Vegas_Kingmaker_100', 'Vegas Kingmaker 100', '維加斯國王100', '维加斯国王100', '{"order": 141, "game_type": "slot", "names": {"en": "Vegas Kingmaker 100", "zh-TW": "維加斯國王100", "zh-CN": "维加斯国王100"}}'],
            ['Big_Snapper', 'Big Snapper', '巨型囓齒魚', '巨型啮鱼', '{"order": 142, "game_type": "slot", "names": {"en": "Big Snapper", "zh-TW": "巨型囓齒魚", "zh-CN": "巨型啮鱼"}}'],
            ['Dead_Mouse_Adventures', 'Dead Mouse Adventures', '亡鼠冒險', '亡鼠冒险', '{"order": 143, "game_type": "slot", "names": {"en": "Dead Mouse Adventures", "zh-TW": "亡鼠冒險", "zh-CN": "亡鼠冒险"}}'],
            ['Bit_Vault', 'Bit Vault', '比特寶庫', '比特宝库', '{"order": 144, "game_type": "slot", "names": {"en": "Bit Vault", "zh-TW": "比特寶庫", "zh-CN": "比特宝库"}}'],
            ['Gladiator', 'Gladiator+', '角鬥士+', '角斗士+', '{"order": 145, "game_type": "slot", "names": {"en": "Gladiator+", "zh-TW": "角鬥士+", "zh-CN": "角斗士+"}}'],
            ['Vegas_Kingmaker_40', 'Vegas Kingmaker 40', '維加斯國王40', '维加斯国王40', '{"order": 146, "game_type": "slot", "names": {"en": "Vegas Kingmaker 40", "zh-TW": "維加斯國王40", "zh-CN": "维加斯国王40"}}'],
            ['Slasher_And_Berry', 'Slasher And Berry', '莓果切切樂', '浆果切切乐', '{"order": 147, "game_type": "slot", "names": {"en": "Slasher And Berry", "zh-TW": "莓果切切樂", "zh-CN": "浆果切切乐"}}'],
            ['Vegas_Kingmaker_20', 'Vegas Kingmaker 20', '維加斯國王20', '维加斯国王20', '{"order": 148, "game_type": "slot", "names": {"en": "Vegas Kingmaker 20", "zh-TW": "維加斯國王20", "zh-CN": "维加斯国王20"}}'],
            ['Vegas_Kingmaker_5', 'Vegas Kingmaker 5', '維加斯國王5', '维加斯国王5', '{"order": 149, "game_type": "slot", "names": {"en": "Vegas Kingmaker 5", "zh-TW": "維加斯國王5", "zh-CN": "维加斯国王5"}}'],
            ['Santas_Sleigh_Workshop', 'Santa’s Sleigh Workshop', '聖誕老人的雪橇工坊', '圣诞老人的雪橇工坊', '{"order": 150, "game_type": "slot", "names": {"en": "Santa’s Sleigh Workshop", "zh-TW": "聖誕老人的雪橇工坊", "zh-CN": "圣诞老人的雪橇工坊"}}'],
            ['Carnival_X', 'Carnival X', '嘉年華 X', '嘉年华 X', '{"order": 151, "game_type": "instant", "names": {"en": "Carnival X", "zh-TW": "嘉年華 X", "zh-CN": "嘉年华 X"}}'],
            ['San_Loong_Fortune', 'San Loong Fortune', '神龍富貴', '神龙富贵', '{"order": 152, "game_type": "instant", "names": {"en": "San Loong Fortune", "zh-TW": "神龍富貴", "zh-CN": "神龙富贵"}}'],
            ['Money_Farm_West', 'Money Farm West', '西部金錢農場', '西部金钱农场', '{"order": 153, "game_type": "slot", "names": {"en": "Money Farm West", "zh-TW": "西部金錢農場", "zh-CN": "西部金钱农场"}}'],
            ['Fortune_Maiden', 'Fortune Maiden', '財運少女', '财运少女', '{"order": 154, "game_type": "slot", "names": {"en": "Fortune Maiden", "zh-TW": "財運少女", "zh-CN": "财运少女"}}'],
            ['Legends_of_the_Wild_Moon', 'Legends of the Wild Moon', '荒月傳奇', '荒月传奇', '{"order": 155, "game_type": "slot", "names": {"en": "Legends of the Wild Moon", "zh-TW": "荒月傳奇", "zh-CN": "荒月传奇"}}'],
            ['Gold_Goal_Plinko', 'Gold Goal Plinko', '金球普林可', '金球普林可', '{"order": 156, "game_type": "instant", "names": {"en": "Gold Goal Plinko", "zh-TW": "金球普林可", "zh-CN": "金球普林可"}}'],
            ['Bursting_Crowns_5', 'Bursting Crowns 5', '爆裂皇冠 5', '爆裂皇冠 5', '{"order": 157, "game_type": "slot", "names": {"en": "Bursting Crowns 5", "zh-TW": "爆裂皇冠 5", "zh-CN": "爆裂皇冠 5"}}'],
            ['Zeus_Blitz_Power_Strike', 'Zeus Blitz: Power Strike', '宙斯雷霆之擊', '宙斯雷霆之击', '{"order": 158, "game_type": "slot", "names": {"en": "Zeus Blitz: Power Strike", "zh-TW": "宙斯雷霆之擊", "zh-CN": "宙斯雷霆之击"}}'],
            ['40_Splendid_Sevens', '40 Splendid Sevens', '40 華麗 7 號', '40 华丽 7 号', '{"order": 159, "game_type": "slot", "names": {"en": "40 Splendid Sevens", "zh-TW": "40 華麗 7 號", "zh-CN": "40 华丽 7 号"}}'],
            ['Sugar_Loot_Spark', 'Sugar Loot Spark', '甜蜜奪寶閃光', '甜蜜夺宝闪光', '{"order": 160, "game_type": "slot", "names": {"en": "Sugar Loot Spark", "zh-TW": "甜蜜奪寶閃光", "zh-CN": "甜蜜夺宝闪光"}}'],
            ['Cat_n_Rat', 'Cat \'n Rat', '貓與老鼠', '猫与老鼠', '{"order": 161, "game_type": "slot", "names": {"en": "Cat \'n Rat", "zh-TW": "貓與老鼠", "zh-CN": "猫与老鼠"}}'],
            ['Bursting_Crowns_40', 'Bursting Crowns 40', '爆裂皇冠 40', '爆裂皇冠 40', '{"order": 162, "game_type": "slot", "names": {"en": "Bursting Crowns 40", "zh-TW": "爆裂皇冠 40", "zh-CN": "爆裂皇冠 40"}}'],
            ['Bursting_Crowns_100', 'Bursting Crowns 100', '爆裂皇冠 100', '爆裂皇冠 100', '{"order": 163, "game_type": "slot", "names": {"en": "Bursting Crowns 100", "zh-TW": "爆裂皇冠 100", "zh-CN": "爆裂皇冠 100"}}'],
            ['Bursting_Crowns_20', 'Bursting Crowns 20', '爆裂皇冠 20', '爆裂皇冠 20', '{"order": 164, "game_type": "slot", "names": {"en": "Bursting Crowns 20", "zh-TW": "爆裂皇冠 20", "zh-CN": "爆裂皇冠 20"}}'],
        ];
    }

    public function up(): void
    {
        $platform = $this->fetchRow("SELECT id FROM `game_platform` WHERE `code` = 'GAS' LIMIT 1");
        if (!$platform) {
            $this->output->writeln('<error>找不到 GameArt（GAS）平台，請先執行 20261127000000_add_gameart_platform.php</error>');
            return;
        }
        $platformId = (int)$platform['id'];
        $now = date('Y-m-d H:i:s');

        // 1) 匯入 game_extend
        foreach ($this->getGames() as [$code, $nameEn, $nameTw, $nameCn, $orgData]) {
            // SQL-escape single quotes inside each value
            $sCode    = str_replace("'", "''", $code);
            $sNameEn  = str_replace("'", "''", $nameEn);
            $sOrgData = str_replace("'", "''", $orgData);
            $this->execute("
                INSERT INTO `game_extend` (
                    `game_id`, `platform_id`, `cate_id`, `name`, `code`,
                    `table_name`, `logo`, `status`, `is_new`, `is_hot`, `org_data`, `created_at`, `updated_at`
                ) VALUES (
                    '{$sCode}', {$platformId}, 2, '{$sNameEn}', '{$sCode}',
                    'GAS', '', 0, 0, 0, '{$sOrgData}', '{$now}', '{$now}'
                )
                ON DUPLICATE KEY UPDATE
                    `name`       = VALUES(`name`),
                    `org_data`   = VALUES(`org_data`),
                    `updated_at` = VALUES(`updated_at`)
            ");
        }

        // 2) game_extend -> game（只補尚未建立的）
        $this->execute("
            INSERT INTO `game` (
                `platform_id`, `cate_id`, `game_extend_id`, `status`, `sort`,
                `is_new`, `is_hot`, `is_ios`, `display_mode`, `channel_hidden`, `created_at`, `updated_at`
            )
            SELECT
                {$platformId}, 2, ge.`id`,
                0,
                COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT(ge.`org_data`, '$.order')) AS UNSIGNED), 0),
                0, 0, 1, 3,
                JSON_ARRAY(''),
                '{$now}', '{$now}'
            FROM `game_extend` ge
            LEFT JOIN `game` g
                ON g.`game_extend_id` = ge.`id`
               AND g.`platform_id` = {$platformId}
               AND g.`deleted_at` IS NULL
            WHERE ge.`platform_id` = {$platformId}
              AND g.`id` IS NULL
        ");

        // 3) game -> game_content（四語系，含實際翻譯）
        // MySQL JSON 路徑：含連字號的 key 必須用雙引號包住，如 $."zh-TW"
        $langPathMap = [
            'zh-TW' => '$.names."zh-TW"',
            'zh-CN' => '$.names."zh-CN"',
            'en'    => '$.names.en',
            'jp'    => '$.names."zh-TW"',
        ];
        foreach ($langPathMap as $lang => $jsonPath) {
            $this->execute("
                INSERT INTO `game_content` (
                    `game_id`, `platform_id`, `name`, `lang`, `description`, `picture`, `created_at`, `updated_at`
                )
                SELECT
                    g.`id`, {$platformId},
                    COALESCE(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(ge.`org_data`, '{$jsonPath}')), ''), ge.`name`),
                    '{$lang}',
                    '', '', '{$now}', '{$now}'
                FROM `game` g
                JOIN `game_extend` ge ON ge.`id` = g.`game_extend_id`
                LEFT JOIN `game_content` gc
                    ON gc.`game_id` = g.`id` AND gc.`lang` = '{$lang}'
                WHERE g.`platform_id` = {$platformId}
                  AND g.`deleted_at` IS NULL
                  AND gc.`id` IS NULL
            ");
        }

        $extendCount  = $this->fetchRow("SELECT COUNT(*) AS c FROM `game_extend` WHERE `platform_id` = {$platformId}");
        $gameCount    = $this->fetchRow("SELECT COUNT(*) AS c FROM `game` WHERE `platform_id` = {$platformId} AND `deleted_at` IS NULL");
        $contentCount = $this->fetchRow("
            SELECT COUNT(*) AS c FROM `game_content` gc
            JOIN `game` g ON g.`id` = gc.`game_id`
            WHERE g.`platform_id` = {$platformId} AND g.`deleted_at` IS NULL
        ");
        $this->output->writeln(sprintf(
            '<info>GameArt 匯入完成：game_extend=%d, game=%d, game_content=%d</info>',
            $extendCount['c'], $gameCount['c'], $contentCount['c']
        ));
    }

    public function down(): void
    {
        $platform = $this->fetchRow("SELECT id FROM `game_platform` WHERE `code` = 'GAS' LIMIT 1");
        if (!$platform) return;
        $platformId = (int)$platform['id'];

        $this->execute("
            DELETE gc FROM `game_content` gc
            JOIN `game` g ON g.`id` = gc.`game_id`
            WHERE g.`platform_id` = {$platformId}
        ");
        $this->execute("DELETE FROM `game` WHERE `platform_id` = {$platformId}");
        $this->execute("DELETE FROM `game_extend` WHERE `platform_id` = {$platformId}");
        $this->output->writeln('<info>已移除 GameArt 的 game_extend / game / game_content</info>');
    }
}
